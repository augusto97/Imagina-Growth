<?php

use App\Domain\Capture\LeadAds\AdLeadData;
use App\Domain\Capture\LeadAds\MetaLeadAds;
use App\Domain\Capture\LeadAds\ProcessAdLead;
use App\Domain\Capture\Models\LeadAdLead;
use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Channels\Drivers\MetaMessengerDriver;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\MetaPageSubscription;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Services\Leads\Jobs\QualifyLeadWithAi;
use App\Domain\Services\Leads\Jobs\RescoreLeadHistory;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\BlindIndex;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Connections\Support\ConnectionFixtures;

require_once __DIR__.'/CaptureFixtures.php';

/*
 * Leads de anuncios (rediseño v2 §11.3, modulos.md M18): Meta Lead Ads con la conexión de Meta (suscripción de la
 * página a `leadgen`, webhook verificado con la firma de la app, el lead leído por la Graph API) y los formularios de
 * clientes potenciales de Google Ads por webhook con la clave del espacio de trabajo. Idempotentes, sin consentimiento
 * de marketing salvo la casilla asignada al canal, y los de prueba marcados. Todo con Http::fake.
 */
uses(ConnectionFixtures::class);

const CAPTURE_META_SCOPES = ['ads_management', 'ads_read', 'business_management', 'pages_show_list', 'pages_manage_metadata', 'pages_messaging',
    'leads_retrieval', 'pages_read_engagement', 'pages_manage_ads'];

beforeEach(function () {
    $this->setUpConnections();
    $this->useIngestInfrastructure();
    config(['igr-messaging.meta.app_secret' => 'meta-app-secret']);
    Queue::fake([QualifyLeadWithAi::class, RescoreLeadHistory::class]);
    $this->travelTo(CarbonImmutable::parse('2026-11-30 10:00', 'America/Bogota'));
    $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
    FakeMessageDispatcher::install();
});

function captureMetaConnection(object $test, array $scopes = CAPTURE_META_SCOPES): OAuthConnection
{
    return captureIn($test->ws, fn () => OAuthConnection::query()->create([
        'workspace_id' => $test->ws->id, 'provider' => 'meta', 'subject' => '', 'status' => 'active', 'external_id' => '777',
        'account_name' => 'Clínica Sonrisa SAS', 'scopes' => $scopes, 'credentials' => ['access_token' => 'EAAsys-usuario-sistema'],
    ]));
}

function captureMetaPage(object $test): string
{
    Http::fake([
        'graph.test/v27.0/5555555/subscribed_apps' => function (Request $r) {
            return $r->method() === 'GET'
                ? Http::response(['data' => [['id' => '1234', 'name' => 'Imagina Growth', 'subscribed_fields' => ['messages', 'messaging_postbacks']]]])
                : Http::response(['success' => true]);
        },
        'graph.test/v27.0/5555555?*' => Http::response(['id' => '5555555', 'name' => 'Clínica Sonrisa', 'access_token' => 'EAApagina-secreta']),
        'graph.test/v27.0/5555555/leadgen_forms*' => Http::response(['data' => [[
            'id' => '880001', 'name' => 'Valoración gratis', 'status' => 'ACTIVE',
            'questions' => [['key' => 'full_name', 'label' => 'Nombre completo', 'type' => 'FULL_NAME'], ['key' => 'phone_number', 'label' => 'Teléfono', 'type' => 'PHONE'],
                ['key' => 'email', 'label' => 'Correo', 'type' => 'EMAIL'], ['key' => 'que_servicio_te_interesa', 'label' => '¿Qué servicio te interesa?', 'type' => 'CUSTOM']],
            'legal_content' => ['custom_disclaimer' => ['checkboxes' => [
                ['key' => 'optin_whatsapp', 'text' => 'Quiero recibir promociones de Clínica Sonrisa por WhatsApp', 'is_required' => false, 'is_checked_by_default' => false],
                ['key' => 'optin_premarcada', 'text' => 'Acepto todo', 'is_required' => false, 'is_checked_by_default' => true],
            ]]],
        ]]]),
    ]);
    $res = $test->actingAs($test->owner)->postJson("{$test->api}/capture/lead-ads/meta/pages", ['page_id' => '5555555'])->assertCreated();
    expect($res->getContent())->not->toContain('EAApagina');

    return (string) $res->json('id');
}

/** El aviso `leadgen` de la página, firmado con la clave secreta de la app. */
function captureLeadgen(object $test, string $leadgenId, string $secret = 'meta-app-secret', string $page = '5555555')
{
    $body = (string) json_encode(['object' => 'page', 'entry' => [['id' => $page, 'time' => time(), 'changes' => [['field' => 'leadgen', 'value' => [
        'ad_id' => '120200000001', 'form_id' => '880001', 'leadgen_id' => $leadgenId, 'created_time' => time(), 'page_id' => $page, 'adgroup_id' => '120200000002',
    ]]]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret),
    ], $body);
}

function captureFakeLead(string $leadgenId, array $boxes = [['checkbox_key' => 'optin_whatsapp', 'is_checked' => '1']]): void
{
    Http::fake(["graph.test/v27.0/{$leadgenId}?*" => Http::response([
        'id' => $leadgenId, 'created_time' => '2026-11-30T14:55:00+0000', 'form_id' => '880001', 'platform' => 'ig', 'is_organic' => false,
        'ad_id' => '120200000001', 'ad_name' => 'Video sonrisa', 'adset_id' => '120200000002', 'adset_name' => 'Manizales 25-45',
        'campaign_id' => '120200000003', 'campaign_name' => 'Valoración gratis noviembre',
        'field_data' => [
            ['name' => 'full_name', 'values' => ['Luisa Fernanda Gómez']], ['name' => 'phone_number', 'values' => ['+573104445566']],
            ['name' => 'email', 'values' => ['luisa@example.com']], ['name' => 'que_servicio_te_interesa', 'values' => ['Ortodoncia']],
            ['name' => 'numero_de_cedula', 'values' => ['1053000000']],
        ],
        'custom_disclaimer_responses' => $boxes,
    ])]);
}

it('sin la app de Meta de la plataforma, el dueño lee a quién pedírselo y solo el administrador ve la ruta del ajuste', function () {
    config(['igr-connections.meta.app_id' => '']);
    $state = $this->actingAs($this->owner)->getJson("{$this->api}/capture/lead-ads")->assertOk();
    expect($state->json('meta.status'))->toBe('not_configured')
        ->and($state->json('meta.message'))->toContain('Pídele a quien te dio acceso')->not->toContain('Plataforma → Ajustes');

    $this->owner->forceFill(['is_platform_admin' => true])->save();
    $state = $this->actingAs($this->owner->fresh())->getJson("{$this->api}/capture/lead-ads")->assertOk();
    expect($state->json('meta.message'))->toContain('Plataforma → Ajustes → Meta');
});

it('sin conexión o sin permisos el estado lo dice en palabras y no deja conectar la página', function () {
    $state = $this->actingAs($this->owner)->getJson("{$this->api}/capture/lead-ads")->assertOk();
    expect($state->json('meta.status'))->toBe('not_connected')->and($state->json('meta.message'))->toContain('Conecta Meta en Conexiones')
        ->and($state->json('google.status'))->toBe('not_configured');

    captureMetaConnection($this, ['ads_management', 'pages_show_list', 'pages_messaging']);
    $state = $this->actingAs($this->owner)->getJson("{$this->api}/capture/lead-ads")->assertOk();
    expect($state->json('meta.status'))->toBe('missing_permissions')
        ->and($state->json('meta.message'))->toContain('leer los clientes potenciales de tus formularios')->toContain('vuelva a conectarla en Conexiones')
        ->and($state->json('meta.message'))->not->toContain('leads_retrieval')
        ->and(array_column($state->json('meta.missing_permissions'), 'scope'))->toContain('leads_retrieval');
    $this->actingAs($this->owner)->postJson("{$this->api}/capture/lead-ads/meta/pages", ['page_id' => '5555555'])
        ->assertUnprocessable()->assertJsonValidationErrors('page_id');
});

it('suscribe la página a leadgen sin quitarle los campos de Messenger y mapea la casilla de cada canal', function () {
    captureMetaConnection($this);
    $source = captureMetaPage($this);
    // La lista completa de la página (0.69.4), unida a lo que ya tenía: Meta reemplaza la lista en cada POST.
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '5555555/subscribed_apps')
        && $r['subscribed_fields'] === 'messages,messaging_postbacks,message_deliveries,message_reads,messaging_referrals,message_reactions,message_echoes,standby,messaging_handovers,feed,leadgen'
        && $r->hasHeader('Authorization', 'Bearer EAApagina-secreta'));
    $model = LeadAdSource::withoutWorkspaceScope()->sole();
    expect($model->status)->toBe('active')->and($model->secret)->toBe('EAApagina-secreta')
        ->and((string) DB::table('lead_ad_sources')->value('secret'))->not->toContain('EAApagina');
    $state = $this->actingAs($this->owner)->getJson("{$this->api}/capture/lead-ads")->assertOk();
    expect($state->json('meta.status'))->toBe('active')->and($state->json('meta.pages.0'))->toMatchArray(['page_id' => '5555555', 'name' => 'Clínica Sonrisa'])
        ->and($state->getContent())->not->toContain('EAApagina');

    $forms = $this->actingAs($this->owner)->getJson("{$this->api}/capture/lead-ads/sources/{$source}/forms")->assertOk();
    expect($forms->json('data.0.checkboxes.1'))->toMatchArray(['key' => 'optin_premarcada', 'checked_by_default' => true]);
    // Una casilla marcada por defecto no sirve como consentimiento; una que no existe, tampoco.
    $this->actingAs($this->owner)->putJson("{$this->api}/capture/lead-ads/sources/{$source}/forms/880001", ['consent' => [['key' => 'optin_premarcada', 'channel' => 'whatsapp']]])
        ->assertUnprocessable()->assertJsonValidationErrors('consent.0.key');
    $this->actingAs($this->owner)->putJson("{$this->api}/capture/lead-ads/sources/{$source}/forms/880001", ['consent' => [['key' => 'inventada', 'channel' => 'email']]])
        ->assertUnprocessable();
    $saved = $this->actingAs($this->owner)->putJson("{$this->api}/capture/lead-ads/sources/{$source}/forms/880001", [
        'consent' => [['key' => 'optin_whatsapp', 'channel' => 'whatsapp']], 'service_key' => 'que_servicio_te_interesa',
    ])->assertOk();
    expect($saved->json('mapping.consent.0'))->toMatchArray(['key' => 'optin_whatsapp', 'channel' => 'whatsapp', 'text' => 'Quiero recibir promociones de Clínica Sonrisa por WhatsApp']);
});

it('el aviso de Meta con la firma de la app crea el contacto y el lead con la campaña; la casilla asignada da el consentimiento con su prueba', function () {
    captureMetaConnection($this);
    $source = captureMetaPage($this);
    $this->actingAs($this->owner)->putJson("{$this->api}/capture/lead-ads/sources/{$source}/forms/880001", [
        'consent' => [['key' => 'optin_whatsapp', 'channel' => 'whatsapp']], 'service_key' => 'que_servicio_te_interesa',
    ])->assertOk();
    captureFakeLead('990001');
    $events = captureEvents();

    // Firma inválida: 403 y nada.
    captureLeadgen($this, '990001', 'otra-clave')->assertForbidden();
    expect(LeadAdLead::withoutWorkspaceScope()->count())->toBe(0);

    captureLeadgen($this, '990001')->assertOk();
    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/990001?') && $r->hasHeader('Authorization', 'Bearer EAApagina-secreta') && str_contains($r->url(), 'campaign_name'));
    $contact = captureIn($this->ws, fn () => Contact::query()->where('phone_bidx', BlindIndex::phone($this->ws->id, '+573104445566'))->sole());
    expect($contact->first_name)->toBe('Luisa')->and($contact->last_name)->toBe('Fernanda Gómez')->and($contact->email)->toBe('luisa@example.com')
        ->and($contact->first_source)->toMatchArray(['channel' => 'paid_meta', 'utm_source' => 'instagram', 'via' => 'meta_lead_ads']);

    $consent = DB::table('contact_consents')->where('contact_id', $contact->id)->where('status', 'granted')->get();
    expect($consent->pluck('channel')->all())->toBe(['whatsapp'])->and($consent->first()->source)->toBe('meta_lead_ads');
    $evidence = json_decode((string) DB::table('consent_events')->where('contact_id', $contact->id)->value('evidence'), true);
    expect($evidence)->toMatchArray(['platform' => 'meta', 'form_id' => '880001', 'lead' => '990001', 'question' => 'optin_whatsapp', 'answer' => 'checked',
        'text' => 'Quiero recibir promociones de Clínica Sonrisa por WhatsApp', 'campaign_id' => '120200000003']);

    $lead = captureIn($this->ws, fn () => Lead::query()->sole());
    $row = captureIn($this->ws, fn () => LeadAdLead::query()->sole());
    expect($lead->origin)->toBe('meta_lead_ads')->and($lead->origin_ref)->toBe($row->publicId())->and($lead->service)->toBe('Ortodoncia')
        ->and($lead->source)->toMatchArray(['channel' => 'paid_meta', 'utm_source' => 'instagram', 'utm_medium' => 'paid_social', 'utm_campaign' => 'Valoración gratis noviembre',
            'campaign_id' => '120200000003', 'adset_id' => '120200000002', 'adset_name' => 'Manizales 25-45', 'ad_id' => '120200000001', 'ad_name' => 'Video sonrisa',
            'form_id' => 'meta:880001', 'form_name' => 'Valoración gratis'])
        ->and($row->status)->toBe('processed')->and($row->lead_id)->toBe($lead->id)->and($row->consents)->toBe(['whatsapp'])
        ->and($row->data['answers'])->not->toHaveKey('numero_de_cedula') // minimización
        ->and((string) DB::table('lead_ad_leads')->value('data'))->not->toContain('Luisa');
    $created = collect($events)->firstWhere('event', 'lead.created');
    expect($created->envelope['properties'])->toMatchArray(['origin' => 'meta_lead_ads', 'channel' => 'paid_meta', 'form_id' => 'meta:880001']);

    // Idempotente por leadgen_id: el mismo aviso otra vez no lee ni crea nada.
    $calls = count(Http::recorded());
    captureLeadgen($this, '990001')->assertOk();
    expect(count(Http::recorded()))->toBe($calls)->and(LeadAdLead::withoutWorkspaceScope()->count())->toBe(1)
        ->and(captureIn($this->ws, fn () => Lead::query()->count()))->toBe(1);
});

it('sin casilla asignada (o sin marcar) el lead entra sin consentimiento de marketing', function () {
    captureMetaConnection($this);
    captureMetaPage($this);
    captureFakeLead('990002');
    captureLeadgen($this, '990002')->assertOk();
    expect(captureIn($this->ws, fn () => Lead::query()->sole()->origin))->toBe('meta_lead_ads')
        ->and(DB::table('contact_consents')->count())->toBe(0);
});

it('0.44.1: un formulario sin ajustes se nombra con lo que dice Meta en la lista y en el origen del lead, y se pide una sola vez', function () {
    captureMetaConnection($this);
    captureMetaPage($this);
    foreach (['990011', '990012'] as $i => $leadgenId) {
        Http::fake(["graph.test/v27.0/{$leadgenId}?*" => Http::response([
            'id' => $leadgenId, 'created_time' => '2026-11-30T14:55:00+0000', 'form_id' => '880077', 'platform' => 'fb',
            'field_data' => [['name' => 'email', 'values' => ["persona{$i}@example.com"]]],
        ])]);
    }
    Http::fake(['graph.test/v27.0/880077?*' => Http::response(['id' => '880077', 'name' => 'Promo diciembre'])]);

    captureLeadgen($this, '990011')->assertOk();
    captureLeadgen($this, '990012')->assertOk();

    // El nombre se pidió a Meta una sola vez, con el token de la página, y quedó en el lead y en su origen.
    $asked = collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), '/880077?'));
    expect($asked)->toHaveCount(1)
        ->and($asked->first()[0]->hasHeader('Authorization', 'Bearer EAApagina-secreta'))->toBeTrue();
    $leads = captureIn($this->ws, fn () => Lead::query()->get());
    expect($leads)->toHaveCount(2)
        ->and($leads->pluck('source')->pluck('form_name')->unique()->all())->toBe(['Promo diciembre']);

    $list = $this->actingAs($this->owner)->getJson("{$this->api}/capture/lead-ads/leads")->assertOk();
    expect(collect($list->json('data'))->pluck('form_name')->unique()->all())->toBe(['Promo diciembre']);

    // Un lead de antes (sin el nombre guardado) también lo muestra, con el que ya se pidió.
    captureIn($this->ws, function () {
        $row = LeadAdLead::query()->where('external_id', '990011')->sole();
        $data = (array) $row->data;
        unset($data['form_name']);
        $row->forceFill(['data' => $data])->save();
    });
    $list = $this->actingAs($this->owner)->getJson("{$this->api}/capture/lead-ads/leads")->assertOk();
    expect(collect($list->json('data'))->firstWhere('form_id', '880077')['form_name'])->toBe('Promo diciembre')
        ->and(collect($list->json('data'))->pluck('form_name')->filter()->count())->toBe(2);
});

it('un error de permisos de Meta deja el lead y la página con el mensaje en palabras, y se reintenta al reconectar', function () {
    captureMetaConnection($this);
    captureMetaPage($this);
    Http::fake(['graph.test/v27.0/990003?*' => Http::response(['error' => ['code' => 200, 'message' => '(#200) Requires leads_retrieval permission', 'type' => 'OAuthException']], 403)]);
    captureLeadgen($this, '990003')->assertOk();
    $row = LeadAdLead::withoutWorkspaceScope()->sole();
    // 0.69.5: en palabras y con lo que respondió Meta (mensaje y código), para saber el motivo exacto.
    expect($row->status)->toBe('failed')->and($row->error)->toContain('Meta no deja leer los clientes potenciales')
        ->toContain('Requires leads_retrieval permission')->toContain('código 200')->not->toContain('EAA');
    $state = $this->actingAs($this->owner)->getJson("{$this->api}/capture/lead-ads")->assertOk();
    expect($state->json('meta.status'))->toBe('error')->and($state->json('meta.message'))->toContain('Vuelve a conectar Meta');
    $list = $this->actingAs($this->owner)->getJson("{$this->api}/capture/lead-ads/leads?status=failed")->assertOk();
    expect($list->json('data.0.error'))->toContain('Meta no deja leer');

    $this->refake(['graph.test/v27.0/990003?*' => Http::response(['id' => '990003', 'form_id' => '880001', 'field_data' => [['name' => 'email', 'values' => ['ana@example.com']]]])]);
    $this->actingAs($this->owner)->postJson("{$this->api}/capture/lead-ads/leads/{$row->publicId()}/retry")->assertOk()->assertJsonPath('status', 'processed');
    expect(LeadAdSource::withoutWorkspaceScope()->sole()->status)->toBe('active');
});

it('0.69.4: desconectar la página no le quita leadgen en Meta y sus avisos se ignoran con el motivo, aunque esté en Messenger', function () {
    captureMetaConnection($this);
    $source = captureMetaPage($this);
    $posts = fn () => collect(Http::recorded())->filter(fn ($pair) => $pair[0]->method() === 'POST' && str_ends_with($pair[0]->url(), '5555555/subscribed_apps'))->count();
    $before = $posts();
    $this->actingAs($this->owner)->deleteJson("{$this->api}/capture/lead-ads/meta/pages/{$source}")->assertOk()->assertJsonPath('status', 'disabled');
    expect($posts())->toBe($before);

    // La misma página en Messenger de este espacio de trabajo no la vuelve a prender: la apagaron a propósito.
    captureMessengerPage($this, '5555555');
    Log::spy();
    captureLeadgen($this, '990009')->assertOk();
    expect(LeadAdLead::withoutWorkspaceScope()->count())->toBe(0)->and(LeadAdSource::withoutWorkspaceScope()->sole()->status)->toBe('disabled');
    Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $ctx = []) => $m === 'igr.capture.leadgen_unmatched'
        && $ctx === ['page' => '5555555', 'leadgen' => '990009', 'reason' => 'disabled'])->once();

    // Volver a conectarla en Leads de anuncios la prende otra vez.
    captureMetaPage($this);
    expect(LeadAdSource::withoutWorkspaceScope()->sole()->status)->toBe('active');
});

it('Google: genera la URL y la clave, valida la clave, crea el lead con el gclid y es idempotente por lead_id', function () {
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/capture/lead-ads/google")->assertCreated();
    $url = (string) $res->json('webhook_url');
    $key = (string) $res->json('key');
    expect($url)->toMatch('#^https://growth\.test/webhooks/google/lead-forms/glf_[A-Za-z0-9]{32}$#')->and(strlen($key))->toBe(40)
        ->and((string) DB::table('lead_ad_sources')->value('secret'))->not->toContain($key);
    $state = $this->actingAs($this->owner)->getJson("{$this->api}/capture/lead-ads")->assertOk();
    expect($state->json('google.status'))->toBe('active')->and($state->getContent())->not->toContain($key)->and($state->json('google.key_hint'))->toBe('••••'.substr($key, -4));
    $path = (string) parse_url($url, PHP_URL_PATH);
    $payload = ['lead_id' => 'TeSter-123-ABCDEFGHIJKL', 'api_version' => '1.0', 'form_id' => 40000000001, 'campaign_id' => 20000000001, 'adgroup_id' => 30000000001,
        'creative_id' => 50000000001, 'gcl_id' => 'EAIaIQobChMI-gclid', 'google_key' => $key, 'is_test' => false, 'user_column_data' => [
            ['column_name' => 'Full Name', 'string_value' => 'Pedro Pérez', 'column_id' => 'FULL_NAME'],
            ['column_name' => 'User Email', 'string_value' => 'pedro@example.com', 'column_id' => 'EMAIL'],
            ['column_name' => 'User Phone', 'string_value' => '+573157778899', 'column_id' => 'PHONE_NUMBER'],
            ['column_name' => '¿Qué servicio necesitas?', 'string_value' => 'Implantes', 'column_id' => 'SERVICIO'],
            ['column_name' => 'Número de cédula', 'string_value' => '79000000', 'column_id' => 'CEDULA'],
        ]];

    $this->postJson($path, ['google_key' => 'mala'] + $payload)->assertForbidden();
    $this->postJson('/webhooks/google/lead-forms/glf_'.str_repeat('x', 32), $payload)->assertNotFound();
    expect(LeadAdLead::withoutWorkspaceScope()->count())->toBe(0);

    $this->postJson($path, $payload)->assertOk()->assertJsonPath('duplicate', false);
    $lead = captureIn($this->ws, fn () => Lead::query()->sole());
    expect($lead->origin)->toBe('google_lead_form')
        ->and($lead->source)->toMatchArray(['channel' => 'paid_google', 'utm_source' => 'google', 'utm_medium' => 'cpc', 'campaign_id' => '20000000001',
            'adset_id' => '30000000001', 'ad_id' => '50000000001', 'form_id' => 'google:40000000001', 'gclid' => 'EAIaIQobChMI-gclid']);
    $contact = captureIn($this->ws, fn () => Contact::query()->sole());
    expect($contact->first_name)->toBe('Pedro')->and($contact->phone)->toBe('+573157778899')->and(DB::table('contact_consents')->count())->toBe(0);
    $row = captureIn($this->ws, fn () => LeadAdLead::query()->sole());
    expect($row->data['answers'])->toHaveKey('servicio')->not->toHaveKey('cedula')->and($row->data)->not->toHaveKey('payload');

    // El mismo lead_id otra vez: 200 sin duplicar.
    $this->postJson($path, $payload)->assertOk()->assertJsonPath('duplicate', true);
    expect(LeadAdLead::withoutWorkspaceScope()->count())->toBe(1)->and(captureIn($this->ws, fn () => Lead::query()->count()))->toBe(1);

    // Rotar la clave: la vieja deja de servir.
    $new = (string) $this->actingAs($this->owner)->postJson("{$this->api}/capture/lead-ads/google")->assertOk()->json('key');
    $this->postJson($path, ['lead_id' => 'otro-1'] + $payload)->assertForbidden();
    $this->postJson($path, ['lead_id' => 'otro-1', 'google_key' => $new] + $payload)->assertOk();
    // Apagado: 404.
    $this->actingAs($this->owner)->deleteJson("{$this->api}/capture/lead-ads/google")->assertOk()->assertJsonPath('status', 'not_configured');
    $this->postJson($path, ['lead_id' => 'otro-2', 'google_key' => $new] + $payload)->assertNotFound();
});

it('Google: los de prueba se marcan y no crean contacto ni lead ni cuentan; la pregunta asignada da el consentimiento', function () {
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/capture/lead-ads/google")->assertCreated();
    $path = (string) parse_url((string) $res->json('webhook_url'), PHP_URL_PATH);
    $key = (string) $res->json('key');
    $columns = [['column_name' => 'User Email', 'string_value' => 'test@example.com', 'column_id' => 'EMAIL'],
        ['column_name' => '¿Quieres recibir novedades por correo?', 'string_value' => 'Sí', 'column_id' => 'NOVEDADES']];
    $this->postJson($path, ['lead_id' => 'TeSter-1', 'form_id' => 41, 'google_key' => $key, 'is_test' => true, 'user_column_data' => $columns])->assertOk();
    $this->postJson($path, ['lead_id' => 'TeSter-1', 'form_id' => 41, 'google_key' => $key, 'is_test' => true, 'user_column_data' => $columns])->assertOk();
    $row = LeadAdLead::withoutWorkspaceScope()->sole();
    expect($row->is_test)->toBeTrue()->and($row->status)->toBe('test')->and(Contact::withoutWorkspaceScope()->count())->toBe(0)
        ->and(LeadAdSource::withoutWorkspaceScope()->sole()->test_received_at)->not->toBeNull();
    $state = $this->actingAs($this->owner)->getJson("{$this->api}/capture/lead-ads")->assertOk();
    expect($state->json('google.source.leads_30d'))->toBe(0)->and($state->json('google.source.test_received_at'))->not->toBeNull();

    // La pregunta del formulario 41 se asigna al correo; un lead real que dice «Sí» queda con consentimiento.
    $source = (string) $state->json('google.source.id');
    $forms = $this->actingAs($this->owner)->getJson("{$this->api}/capture/lead-ads/sources/{$source}/forms")->assertOk();
    expect(array_column($forms->json('data.0.questions'), 'key'))->toContain('novedades');
    $this->actingAs($this->owner)->putJson("{$this->api}/capture/lead-ads/sources/{$source}/forms/41", ['consent' => [['key' => 'NOVEDADES', 'channel' => 'email']]])->assertOk();
    $this->postJson($path, ['lead_id' => 'real-1', 'form_id' => 41, 'google_key' => $key, 'user_column_data' => [
        ['column_name' => 'User Email', 'string_value' => 'maria@example.com', 'column_id' => 'EMAIL'],
        ['column_name' => '¿Quieres recibir novedades por correo?', 'string_value' => 'Sí, por favor', 'column_id' => 'NOVEDADES'],
    ]])->assertOk();
    $consent = DB::table('contact_consents')->where('status', 'granted')->first();
    expect($consent->channel)->toBe('email')->and($consent->source)->toBe('google_lead_form')
        ->and(json_decode((string) DB::table('consent_events')->value('evidence'), true))->toMatchArray(['question' => 'novedades', 'answer' => 'Sí, por favor', 'platform' => 'google']);
});

it('los leads de anuncios de un espacio de trabajo no se ven ni se tocan desde otro', function () {
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/capture/lead-ads/google")->assertCreated();
    $path = (string) parse_url((string) $res->json('webhook_url'), PHP_URL_PATH);
    $this->postJson($path, ['lead_id' => 'x-1', 'google_key' => $res->json('key'), 'user_column_data' => [['column_id' => 'EMAIL', 'string_value' => 'a@example.com']]])->assertOk();
    $source = (string) $this->actingAs($this->owner)->getJson("{$this->api}/capture/lead-ads")->json('google.source.id');
    $row = LeadAdLead::withoutWorkspaceScope()->sole();
    $row->forceFill(['status' => 'failed'])->save();

    $other = $this->userWith2fa();
    $wsB = $this->workspaceFor($other, 'Otro negocio');
    $apiB = "/api/w/{$wsB->publicId()}";
    $state = $this->actingAs($other)->getJson("{$apiB}/capture/lead-ads")->assertOk();
    expect($state->json('google.status'))->toBe('not_configured')->and($state->json('google.source'))->toBeNull();
    expect($this->actingAs($other)->getJson("{$apiB}/capture/lead-ads/leads")->json('data'))->toBe([]);
    $this->actingAs($other)->getJson("{$apiB}/capture/lead-ads/sources/{$source}/forms")->assertNotFound();
    $this->actingAs($other)->putJson("{$apiB}/capture/lead-ads/sources/{$source}/forms/1", ['consent' => []])->assertNotFound();
    $this->actingAs($other)->postJson("{$apiB}/capture/lead-ads/leads/{$row->publicId()}/retry")->assertNotFound();
    $this->actingAs($other)->deleteJson("{$apiB}/capture/lead-ads/meta/pages/{$source}")->assertNotFound();
    // Y la clave del otro espacio de trabajo no abre este webhook.
    $keyB = (string) $this->actingAs($other)->postJson("{$apiB}/capture/lead-ads/google")->assertCreated()->json('key');
    $this->postJson($path, ['lead_id' => 'x-2', 'google_key' => $keyB, 'user_column_data' => []])->assertForbidden();
    // Un rol sin permisos de servicios no cambia nada.
    $viewer = $this->addMember($this->ws, WorkspaceRole::Marketing);
    $this->actingAs($viewer)->postJson("{$this->api}/capture/lead-ads/google")->assertForbidden();
    $this->actingAs($viewer)->getJson("{$this->api}/capture/lead-ads")->assertOk();
});

it('Google: las claves malas no gastan el cupo del formulario; el tope cuenta solo los avisos con la clave buena (0.67.0, auditoría C2)', function () {
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/capture/lead-ads/google")->assertCreated();
    $path = (string) parse_url((string) $res->json('webhook_url'), PHP_URL_PATH);
    $key = (string) $res->json('key');
    config(['igr-hooks.per_minute.google_leads' => 3, 'igr-hooks.bad_per_minute' => 10]);
    $lead = fn (string $id, string $k) => ['lead_id' => $id, 'google_key' => $k, 'user_column_data' => [['column_id' => 'EMAIL', 'string_value' => $id.'@example.com']]];

    // Quien sabe la URL manda claves malas desde muchas redes: cada una cuenta en la suya, no en el formulario.
    for ($i = 1; $i <= 12; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.$i])->postJson($path, $lead('x'.$i, 'mala'))->assertForbidden();
    }
    // Y desde una sola red, pasado el tope, 429 con Retry-After (también con un token que no existe).
    for ($i = 1; $i <= 10; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->postJson('/webhooks/google/lead-forms/glf_'.str_repeat('z', 32), $lead('z'.$i, 'mala'))->assertNotFound();
    }
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->postJson($path, $lead('z', 'mala'))->assertStatus(429)->assertHeader('Retry-After');

    // Los leads reales pasan, aun desde esa red, hasta el tope del formulario.
    foreach (['real-1', 'real-2', 'real-3'] as $id) {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->postJson($path, $lead($id, $key))->assertOk();
    }
    // Pasado el tope del formulario, 503: Google no reintenta un 4xx y el lead real se perdería (0.69.8).
    $this->postJson($path, $lead('real-4', $key))->assertStatus(503)->assertHeader('Retry-After');
    expect(LeadAdLead::withoutWorkspaceScope()->count())->toBe(3);
});

/** Una página conectada solo como canal de Messenger (0.69.4). */
function captureMessengerPage(object $test, string $page, string $token = 'EAApagina-messenger', ?string $connectionId = null, ?Workspace $ws = null): ChannelAccount
{
    $ws ??= $test->ws;

    return captureIn($ws, fn () => ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'messenger', 'provider' => 'meta_messenger',
        'display_name' => 'Imagina La WEB', 'status' => 'active', 'is_default' => true, 'external_id' => $page, 'identity' => 'Imagina La WEB',
        'oauth_connection_id' => $connectionId, 'config' => ['page_id' => $page, 'page_access_token' => $token]]));
}

/** Un aviso de la app de Meta firmado con la clave secreta de la app. */
function captureSignedMeta(object $test, array $payload)
{
    $body = (string) json_encode($payload);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body);
}

/** El aviso `leadgen` del reporte de producción del 18 de diciembre de 2026 (página Imagina La WEB). */
function captureReportedLeadgen(): array
{
    $at = CarbonImmutable::parse('2026-12-18 20:46:44', 'UTC')->getTimestamp();

    return ['object' => 'page', 'entry' => [['id' => '991609680865259', 'time' => $at, 'changes' => [['field' => 'leadgen', 'value' => [
        'leadgen_id' => '1490640885762170', 'page_id' => '991609680865259', 'form_id' => '1170572682384700', 'created_time' => $at,
    ]]]]]];
}

/** El lead del reporte, leído por la Graph API. */
function captureReportedLead(): array
{
    return ['id' => '1490640885762170', 'created_time' => '2026-12-18T20:46:44+0000', 'form_id' => '1170572682384700', 'platform' => 'fb', 'is_organic' => true,
        'field_data' => [['name' => 'full_name', 'values' => ['Andrea Ríos']], ['name' => 'email', 'values' => ['andrea@example.com']],
            ['name' => 'phone_number', 'values' => ['+573001112233']]]];
}

it('0.69.4: el aviso leadgen de una página conectada solo en Messenger crea el lead, y lo lee con el token del usuario del sistema si la página no puede', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 21:00', 'UTC'));
    $connection = captureMetaConnection($this);
    captureMessengerPage($this, '991609680865259', 'EAApagina-messenger', $connection->id);
    // Otro negocio con otra página no recibe nada.
    $other = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    captureMessengerPage($this, '7777777', 'EAAotra-pagina', null, $other);
    Http::fake([
        'graph.test/v27.0/1490640885762170?*' => fn (Request $r) => $r->hasHeader('Authorization', 'Bearer EAAsys-usuario-sistema')
            ? Http::response(captureReportedLead())
            : Http::response(['error' => ['code' => 200, 'message' => '(#200) Requires leads_retrieval permission', 'type' => 'OAuthException']], 403),
        'graph.test/v27.0/1170572682384700?*' => Http::response(['id' => '1170572682384700', 'name' => 'Imagina Growth - Prueba revisión']),
    ]);
    Log::spy();

    captureSignedMeta($this, captureReportedLeadgen())->assertOk();

    $source = LeadAdSource::withoutWorkspaceScope()->sole();
    expect($source->workspace_id)->toBe($this->ws->id)->and($source->external_id)->toBe('991609680865259')->and($source->status)->toBe('active')
        ->and($source->secret)->toBe('EAApagina-messenger')->and($source->settings['auto']['via'])->toBe('messenger')
        ->and(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'lead_ads.meta_page_auto_connected')->count())->toBe(1);
    $lead = captureIn($this->ws, fn () => Lead::query()->sole());
    $contact = captureIn($this->ws, fn () => Contact::query()->findOrFail($lead->contact_id));
    expect($lead->origin)->toBe('meta_lead_ads')
        ->and($lead->source)->toMatchArray(['form_id' => 'meta:1170572682384700', 'form_name' => 'Imagina Growth - Prueba revisión'])
        ->and($contact->first_name)->toBe('Andrea')->and($contact->last_name)->toBe('Ríos')
        ->and($contact->email)->toBe('andrea@example.com')->and($contact->phone)->toBe('+573001112233')
        ->and(captureIn($other, fn () => Lead::query()->count()))->toBe(0);
    // Primero con el token de la página (sin permiso: con y sin los nombres de los anuncios), después con el del usuario
    // del sistema. Cada rechazo queda en el log con el código de Meta y sin tokens.
    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/1490640885762170?') && $r->hasHeader('Authorization', 'Bearer EAAsys-usuario-sistema'));
    Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $ctx = []) => $m === 'igr.capture.meta_lead_read_failed' && ($ctx['token'] ?? null) === 'page'
        && ($ctx['code'] ?? null) === 200 && ! str_contains((string) json_encode($ctx), 'EAA'))->twice();

    // Idempotente por leadgen_id: el mismo aviso otra vez no crea nada.
    captureSignedMeta($this, captureReportedLeadgen())->assertOk();
    expect(LeadAdLead::withoutWorkspaceScope()->count())->toBe(1)->and(captureIn($this->ws, fn () => Lead::query()->count()))->toBe(1);
});

it('0.69.4: sin canal ni página en Leads de anuncios, la recibe el espacio de trabajo cuya conexión de Meta autorizó la página', function () {
    $connection = captureMetaConnection($this);
    captureIn($this->ws, fn () => $connection->forceFill(['assets' => ['granted' => ['pages_show_list' => ['991609680865259']]]])->save());
    Http::fake([
        'graph.test/v27.0/991609680865259?*' => Http::response(['id' => '991609680865259', 'name' => 'Imagina La WEB', 'access_token' => 'EAApagina-de-la-conexion']),
        'graph.test/v27.0/1490640885762170?*' => Http::response(captureReportedLead()),
        'graph.test/v27.0/1170572682384700?*' => Http::response(['id' => '1170572682384700', 'name' => 'Imagina Growth - Prueba revisión']),
    ]);

    captureSignedMeta($this, captureReportedLeadgen())->assertOk();

    $source = LeadAdSource::withoutWorkspaceScope()->sole();
    expect($source->workspace_id)->toBe($this->ws->id)->and($source->settings['auto']['via'])->toBe('connection')
        ->and($source->secret)->toBe('EAApagina-de-la-conexion')->and($source->name)->toBe('Imagina La WEB')
        ->and(captureIn($this->ws, fn () => Lead::query()->count()))->toBe(1);
});

it('0.69.4: un aviso de una página que no está en ningún espacio de trabajo responde 200 y deja el motivo en el log', function () {
    Log::spy();
    captureSignedMeta($this, captureReportedLeadgen())->assertOk();
    expect(LeadAdLead::withoutWorkspaceScope()->count())->toBe(0)->and(LeadAdSource::withoutWorkspaceScope()->count())->toBe(0);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $ctx = []) => $m === 'igr.capture.leadgen_unmatched'
        && $ctx === ['page' => '991609680865259', 'leadgen' => '1490640885762170', 'reason' => 'unknown_page'])->once();

    // Un aviso sin IDs válidos tampoco se descarta en silencio.
    captureSignedMeta($this, ['object' => 'page', 'entry' => [['id' => 'x', 'changes' => [['field' => 'leadgen', 'value' => ['leadgen_id' => 'abc']]]]]])->assertOk();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $ctx = []) => $m === 'igr.capture.leadgen_unmatched' && $ctx === ['reason' => 'invalid_payload'])->once();
});

it('0.69.4: cada suscripción de la página manda la lista completa con leadgen; sin pages_messaging deja feed y leadgen sin borrar nada', function () {
    $current = ['messages', 'leadgen', 'ratings'];
    $this->refake(['graph.test/v27.0/5555555/subscribed_apps' => function (Request $r) use (&$current) {
        if ($r->method() === 'GET') {
            return Http::response(['data' => [['id' => '1234', 'subscribed_fields' => $current]]]);
        }

        return in_array('message_reads', explode(',', (string) $r['subscribed_fields']), true)
            ? Http::response(['error' => ['code' => 200, 'message' => '(#200) To subscribe to the message_reads field, one of these permissions is needed: pages_messaging']], 403)
            : Http::response(['success' => true]);
    }]);
    // Messenger sin pages_messaging: el motivo de Meta, y la página queda con lo de antes más feed y leadgen.
    expect(app(MetaMessengerDriver::class)->subscribePage('5555555', 'EAApagina'))->toContain('pages_messaging');
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['subscribed_fields'] === 'messages,leadgen,ratings,feed');
    // Para Leads de anuncios basta: leadgen quedó.
    expect(app(MetaLeadAds::class)->subscribe('5555555', 'EAApagina'))->toBeNull();

    // Volver a conectar Messenger aunque Meta no diga qué tenía la página: la lista completa, con leadgen.
    $this->refake(['graph.test/v27.0/5555555/subscribed_apps' => fn (Request $r) => $r->method() === 'GET'
        ? Http::response(['error' => ['code' => 2, 'message' => 'Service temporarily unavailable']], 503) : Http::response(['success' => true])]);
    expect(app(MetaMessengerDriver::class)->subscribePage('5555555', 'EAApagina'))->toBeNull();
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['subscribed_fields'] === implode(',', MetaPageSubscription::FIELDS));

    // La nota de la tarjeta de Messenger dice los mismos campos, con leadgen.
    captureMessengerPage($this, '5555555');
    $list = $this->actingAs($this->owner)->getJson("{$this->api}/channels")->assertOk();
    expect(collect($list->json('data'))->firstWhere('provider', 'meta_messenger')['webhook_subscription']['fields'])->toBe(MetaPageSubscription::FIELDS)
        ->and(MetaPageSubscription::FIELDS)->toContain('leadgen')->toContain('feed');
});

it('0.69.4: el comando reprocesa un lead que llegó antes del arreglo y revisa la suscripción de la página', function () {
    captureMessengerPage($this, '5555555', 'EAApagina-secreta');
    captureFakeLead('990070');
    Http::fake(['graph.test/v27.0/880001?*' => Http::response(['id' => '880001', 'name' => 'Valoración gratis'])]);
    $this->artisan('igr:lead-ads:meta', ['leadgen' => '990070', '--page' => '5555555', '--workspace' => $this->ws->publicId()])
        ->expectsOutputToContain('Listo')->assertSuccessful();
    expect(captureIn($this->ws, fn () => Lead::query()->count()))->toBe(1);
    $this->artisan('igr:lead-ads:meta', ['leadgen' => '990070', '--page' => '5555555'])->expectsOutputToContain('ya estaba guardado')->assertSuccessful();

    // Uno que falló (Meta no dejó leerlo) se vuelve a intentar.
    $this->refake(['graph.test/v27.0/990071?*' => Http::response(['error' => ['code' => 200, 'message' => '(#200) Requires leads_retrieval permission']], 403)]);
    $this->artisan('igr:lead-ads:meta', ['leadgen' => '990071', '--page' => '5555555'])->expectsOutputToContain('No se pudo guardar')->assertFailed();
    expect(DB::table('audit_logs')->where('action', 'lead_ads.lead_failed')->count())->toBe(1);
    $this->refake(['graph.test/v27.0/990071?*' => Http::response(['id' => '990071', 'form_id' => '880001', 'field_data' => [['name' => 'email', 'values' => ['ana@example.com']]]]),
        'graph.test/v27.0/880001?*' => Http::response(['id' => '880001', 'name' => 'Valoración gratis'])]);
    $this->artisan('igr:lead-ads:meta', ['leadgen' => '990071', '--page' => '5555555'])->expectsOutputToContain('Listo')->assertSuccessful();
    expect(captureIn($this->ws, fn () => Lead::query()->count()))->toBe(2);

    // Revisar a qué está suscrita la página.
    $this->refake(['graph.test/v27.0/5555555/subscribed_apps' => Http::response(['data' => [['id' => '1234', 'subscribed_fields' => ['messages', 'feed', 'leadgen']]]])]);
    $this->artisan('igr:lead-ads:meta', ['--page' => '5555555', '--check' => true])->expectsOutputToContain('suscrita a leadgen')->assertSuccessful();
    $this->refake(['graph.test/v27.0/5555555/subscribed_apps' => Http::response(['data' => [['id' => '1234', 'subscribed_fields' => ['messages']]]])]);
    $this->artisan('igr:lead-ads:meta', ['--page' => '5555555', '--check' => true])->expectsOutputToContain('NO está suscrita')->assertFailed();

    // Una página que nadie tiene.
    $this->artisan('igr:lead-ads:meta', ['leadgen' => '990072', '--page' => '123456'])->expectsOutputToContain('Ningún espacio de trabajo')->assertFailed();
});

it('0.69.4: si se acaban los reintentos el lead queda fallido con el motivo y en el registro de actividad', function () {
    captureMetaConnection($this);
    captureMetaPage($this);
    $source = LeadAdSource::withoutWorkspaceScope()->sole();
    $row = captureIn($this->ws, fn () => LeadAdLead::query()->create(['workspace_id' => $this->ws->id, 'source_id' => $source->id, 'platform' => 'meta',
        'external_id' => '990080', 'status' => 'received', 'received_at' => now()]));

    (new ProcessAdLead($this->ws->id, $row->id))->failed(new RuntimeException('Redis se cayó'));

    expect($row->refresh()->status)->toBe('failed')->and($row->error)->toContain('varios intentos')->not->toContain('Redis')
        ->and(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'lead_ads.lead_failed')->count())->toBe(1);
    $list = $this->actingAs($this->owner)->getJson("{$this->api}/capture/lead-ads/leads?status=failed")->assertOk();
    expect($list->json('data.0.error'))->toContain('varios intentos');
});

it('0.69.9: un límite de Meta (80005, is_transient) no deja la página en error: el lead sigue recibido con el motivo y se vuelve a pedir', function () {
    captureMetaConnection($this);
    captureMetaPage($this);
    $source = LeadAdSource::withoutWorkspaceScope()->sole();
    $row = captureIn($this->ws, fn () => LeadAdLead::query()->create(['workspace_id' => $this->ws->id, 'source_id' => $source->id, 'platform' => 'meta',
        'external_id' => '990095', 'status' => 'received', 'received_at' => now()]));
    // Meta responde el límite con 400: antes contaba como un problema de permisos («vuelve a conectar»).
    Http::fake(['graph.test/v27.0/990095?*' => Http::response(['error' => ['code' => 80005, 'is_transient' => true, 'type' => 'OAuthException',
        'message' => '(#80005) There have been too many leadgen api calls to this Page.']], 400)]);
    $process = fn () => captureIn($this->ws, fn () => app()->call([new ProcessAdLead($this->ws->id, $row->id), 'handle']));

    expect($process)->toThrow(ConnectionError::class); // la cola lo reintenta con espera
    expect($row->refresh()->status)->toBe('received')->and($row->error)->toContain('Meta limitó por un rato')->toContain('80005')
        ->and($source->refresh()->status)->toBe('active')
        ->and(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'lead_ads.lead_failed')->count())->toBe(0);

    $this->refake(['graph.test/v27.0/990095?*' => Http::response(['id' => '990095', 'form_id' => '880001', 'field_data' => [['name' => 'email', 'values' => ['ana@example.com']]]])]);
    $process();
    expect($row->refresh()->status)->toBe('processed')->and(captureIn($this->ws, fn () => Lead::query()->count()))->toBe(1);
});

it('0.69.4: los valores de ejemplo de la herramienta de pruebas de Meta no quedan como nombre ni teléfono', function () {
    $data = AdLeadData::fromMeta(['field_data' => [
        ['name' => 'full_name', 'values' => ['<test lead: dummy data for full_name>']], ['name' => 'email', 'values' => ['test@fb.com']],
        ['name' => 'phone_number', 'values' => ['<test lead: dummy data for phone_number>']],
    ]]);

    expect($data->answers)->toBe(['email' => 'test@fb.com'])->and($data->phone())->toBeNull()->and($data->names())->toBe([null, null]);
});

/** Lo que manda la herramienta de pruebas de Meta Lead Ads: todos los campos con datos de ejemplo. */
function captureMetaToolLead(): array
{
    return ['id' => '1490640885762170', 'created_time' => '2026-12-18T21:41:00+0000', 'form_id' => '1170572682384700', 'platform' => 'fb', 'is_organic' => false,
        'field_data' => [['name' => 'email', 'values' => ['<test lead: dummy data for email>']],
            ['name' => 'phone_number', 'values' => ['<test lead: dummy data for phone_number>']],
            ['name' => 'full_name', 'values' => ['<test lead: dummy data for full_name>']]]];
}

it('0.69.5: un lead de la herramienta de pruebas de Meta se guarda igual, marcado de prueba y con el nombre del formulario', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 21:45', 'UTC'));
    captureMessengerPage($this, '991609680865259', 'EAApagina-messenger');
    Http::fake([
        'graph.test/v27.0/1490640885762170?*' => Http::response(captureMetaToolLead()),
        'graph.test/v27.0/1170572682384700?*' => Http::response(['id' => '1170572682384700', 'name' => 'Imagina Growth - Prueba revisión']),
    ]);

    captureSignedMeta($this, captureReportedLeadgen())->assertOk();

    $row = LeadAdLead::withoutWorkspaceScope()->sole();
    $lead = captureIn($this->ws, fn () => Lead::query()->sole());
    $contact = captureIn($this->ws, fn () => Contact::query()->findOrFail($lead->contact_id));
    expect($row->status)->toBe('processed')->and($row->is_test)->toBeTrue()->and($row->error)->toBeNull()
        ->and($lead->origin)->toBe('meta_lead_ads')
        ->and($lead->source)->toMatchArray(['form_name' => 'Imagina Growth - Prueba revisión', 'test' => '1'])
        ->and($contact->first_name)->toBe('Lead de prueba')->and($contact->email)->toBeNull()->and($contact->phone)->toBeNull();

    $list = $this->actingAs($this->owner)->getJson("{$this->api}/capture/lead-ads/leads")->assertOk();
    expect($list->json('data.0.status'))->toBe('processed')->and($list->json('data.0.is_test'))->toBeTrue()
        ->and($list->json('data.0.form_name'))->toBe('Imagina Growth - Prueba revisión')
        ->and($list->json('data.0.warnings.0'))->toContain('Lead de prueba de Meta')
        ->and($list->json('data.0.lead_id'))->toBe('ld_'.$lead->id);
    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/leads/{$lead->publicId()}")->assertOk();
    expect($detail->json('source.is_test'))->toBeTrue()->and($detail->json('source.form_name'))->toBe('Imagina Growth - Prueba revisión');

    // Reprocesarlo no crea otra persona ni otro lead.
    $this->artisan('igr:lead-ads:meta', ['leadgen' => '1490640885762170', '--page' => '991609680865259'])->expectsOutputToContain('ya estaba guardado')->assertSuccessful();
    expect(captureIn($this->ws, fn () => Contact::query()->count()))->toBe(1);
});

it('0.69.5: un correo o un teléfono que no sirven no impiden guardar el lead; quedan fuera con el aviso', function () {
    captureMetaConnection($this);
    captureMetaPage($this);
    Http::fake(['graph.test/v27.0/990090?*' => Http::response(['id' => '990090', 'form_id' => '880001', 'field_data' => [
        ['name' => 'full_name', 'values' => ['Carlos Pérez']], ['name' => 'email', 'values' => ['carlos-arroba-correo']], ['name' => 'phone_number', 'values' => ['12']],
    ]])]);
    captureLeadgen($this, '990090')->assertOk();

    $row = LeadAdLead::withoutWorkspaceScope()->sole();
    $lead = captureIn($this->ws, fn () => Lead::query()->sole());
    $contact = captureIn($this->ws, fn () => Contact::query()->findOrFail($lead->contact_id));
    expect($row->status)->toBe('processed')->and($row->is_test)->toBeFalse()
        ->and($contact->first_name)->toBe('Carlos')->and($contact->last_name)->toBe('Pérez')->and($contact->email)->toBeNull()->and($contact->phone)->toBeNull();
    $warnings = $this->actingAs($this->owner)->getJson("{$this->api}/capture/lead-ads/leads")->assertOk()->json('data.0.warnings');
    expect($warnings)->toHaveCount(2)->and($warnings[0])->toContain('correo')->and($warnings[1])->toContain('teléfono');

    // Con un teléfono que sí sirve, el lead se guarda con él aunque el correo no sirva.
    Http::fake(['graph.test/v27.0/990091?*' => Http::response(['id' => '990091', 'form_id' => '880001', 'field_data' => [
        ['name' => 'email', 'values' => ['no es correo']], ['name' => 'phone_number', 'values' => ['3104445599']],
    ]])]);
    captureLeadgen($this, '990091')->assertOk();
    $second = captureIn($this->ws, fn () => Contact::query()->findOrFail(LeadAdLead::query()->where('external_id', '990091')->sole()->contact_id));
    expect($second->phone)->toBe('+573104445599')->and(captureIn($this->ws, fn () => Lead::query()->count()))->toBe(2);
});

it('0.69.5: si Meta no deja leer el lead, el registro de actividad dice el motivo con el código de Meta y el comando lo reprocesa por el formulario', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 21:41', 'UTC'));
    $connection = captureMetaConnection($this);
    captureMessengerPage($this, '991609680865259', 'EAApagina-messenger', $connection->id);
    $refused = ['error' => ['code' => 100, 'error_subcode' => 33, 'type' => 'GraphMethodException',
        'message' => "Unsupported get request. Object with ID '1490640885762170' does not exist, cannot be loaded due to missing permissions, or does not support this operation."]];
    Http::fake(['graph.test/v27.0/1490640885762170?*' => Http::response($refused, 400)]);

    captureSignedMeta($this, captureReportedLeadgen())->assertOk();

    $row = LeadAdLead::withoutWorkspaceScope()->sole();
    expect($row->status)->toBe('failed')->and($row->form_id)->toBe('1170572682384700')
        ->and($row->error)->toContain('Meta no encuentra el lead')->toContain('Unsupported get request')->toContain('código 100, subcódigo 33')
        ->toContain('con los dos accesos')->not->toContain('EAA')
        ->and(mb_strlen((string) $row->error))->toBeLessThanOrEqual(500);
    $log = collect($this->actingAs($this->owner)->getJson("{$this->api}/audit-logs")->assertOk()->json('data'))->firstWhere('action', 'lead_ads.lead_failed');
    expect($log['label'])->toStartWith('Un lead de anuncios no se pudo guardar: Meta no encuentra el lead')->toContain('código 100, subcódigo 33');

    // Reprocesar el último lead del formulario sin saber su ID, cuando Meta ya deja leerlo.
    $this->refake([
        'graph.test/v27.0/1490640885762170?*' => Http::response(captureMetaToolLead()),
        'graph.test/v27.0/1170572682384700?*' => Http::response(['id' => '1170572682384700', 'name' => 'Imagina Growth - Prueba revisión']),
    ]);
    $this->artisan('igr:lead-ads:meta', ['--page' => '991609680865259', '--form' => '1170572682384700'])
        ->expectsOutputToContain('Último lead del formulario 1170572682384700: 1490640885762170')->expectsOutputToContain('Listo')->assertSuccessful();
    expect($row->refresh()->status)->toBe('processed')->and(LeadAdSource::withoutWorkspaceScope()->sole()->status)->toBe('active')
        ->and(captureIn($this->ws, fn () => Lead::query()->sole()->source['form_name'] ?? null))->toBe('Imagina Growth - Prueba revisión');

    // Un formulario del que no llegó ningún aviso: toma el último lead que tiene Meta.
    $this->refake([
        'graph.test/v27.0/1170572682384799/leads?*' => Http::response(['data' => [['id' => '1490640885762199', 'created_time' => '2026-12-18T21:50:00+0000']]]),
        'graph.test/v27.0/1490640885762199?*' => Http::response(['id' => '1490640885762199', 'form_id' => '1170572682384799',
            'field_data' => [['name' => 'email', 'values' => ['marta@example.com']]]]),
        'graph.test/v27.0/1170572682384799?*' => Http::response(['id' => '1170572682384799', 'name' => 'Otro formulario']),
    ]);
    $this->artisan('igr:lead-ads:meta', ['--page' => '991609680865259', '--form' => '1170572682384799'])
        ->expectsOutputToContain('en Meta: 1490640885762199')->expectsOutputToContain('Listo')->assertSuccessful();
    expect(captureIn($this->ws, fn () => Lead::query()->count()))->toBe(2);
});

it('guarda la pregunta y la opción que vio la persona, no las claves de Meta, y lo que se eligió no guardar no queda (0.75.0)', function () {
    captureMetaConnection($this);
    $source = captureMetaPage($this);
    Http::fake([
        'graph.test/v27.0/880001?*' => Http::response(['name' => 'Valoración gratis', 'questions' => [
            ['key' => 'full_name', 'label' => 'Nombre completo', 'type' => 'FULL_NAME'],
            ['key' => '¿cuál_es_tu_presupuesto?', 'label' => '¿Cuál es tu presupuesto?', 'type' => 'CUSTOM', 'options' => [
                ['key' => 'de_5_a_10', 'value' => 'De 5 a 10 millones'], ['key' => 'mas_de_10', 'value' => 'Más de 10 millones'],
            ]],
            ['key' => 'pregunta_3', 'label' => '¿Cuál es tu número de cédula?', 'type' => 'CUSTOM'],
        ]]),
        'graph.test/v27.0/99101?*' => Http::response(['id' => '99101', 'created_time' => '2026-11-30T14:55:00+0000', 'form_id' => '880001', 'platform' => 'fb', 'field_data' => [
            ['name' => 'full_name', 'values' => ['Luisa Gómez']], ['name' => 'phone_number', 'values' => ['+573104445566']],
            ['name' => '¿cuál_es_tu_presupuesto?', 'values' => ['mas_de_10']], ['name' => 'pregunta_3', 'values' => ['1053000000']],
            ['name' => '¿qué_día_prefieres?', 'values' => ['El viernes']], ['name' => 'estado_civil', 'values' => ['Soltera']],
        ]]),
    ]);
    $this->actingAs($this->owner)->putJson("{$this->api}/capture/lead-ads/sources/{$source}/forms/880001", ['consent' => [], 'skip' => ['estado_civil']])->assertOk()
        ->assertJsonPath('mapping.skip', ['estado_civil']);
    captureLeadgen($this, '99101')->assertOk();

    $row = captureIn($this->ws, fn () => LeadAdLead::query()->sole());
    expect((string) json_encode($row->data, JSON_UNESCAPED_UNICODE))->not->toContain('1053000000')->not->toContain('Soltera');
    $lead = captureIn($this->ws, fn () => Lead::query()->sole());
    $shown = $this->getJson("{$this->api}/leads/{$lead->publicId()}")->assertOk()->json();
    expect(array_column(($shown['form_answers'] ?? $shown['data']['form_answers'])[0]['answers'], 'answer', 'question'))
        ->toBe(['¿Cuál es tu presupuesto?' => 'Más de 10 millones', '¿Qué día prefieres?' => 'El viernes']);
});
