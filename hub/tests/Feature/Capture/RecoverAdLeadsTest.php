<?php

use App\Domain\Capture\LeadAds\ProcessAdLead;
use App\Domain\Capture\LeadAds\ReceiveAdLead;
use App\Domain\Capture\Models\LeadAdLead;
use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Connections\Mail\ConnectionAlertMail;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Support\ConnectionAlerts;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\Suppression;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Notices\Models\Notice;
use App\Domain\Services\Contracts\LeadIntake;
use App\Domain\Services\Data\LeadIntakeInput;
use App\Domain\Services\Leads\Jobs\QualifyLeadWithAi;
use App\Domain\Services\Leads\Jobs\RescoreLeadHistory;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Workspaces\Enums\WorkspaceRole;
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
 * Los leads de Meta que nunca llegaron (0.80.0): «Traer los que faltan» por formulario y la revisión diaria. Entran con su
 * fecha real, marcados «recuperado» y sin bienvenida, avisos ni IA, y no repiten los que ya están. Y el aviso al equipo
 * cuando una página o una cuenta deja de traer leads.
 */
uses(ConnectionFixtures::class);

beforeEach(function () {
    $this->setUpConnections();
    $this->useIngestInfrastructure();
    config(['igr-messaging.meta.app_secret' => 'meta-app-secret']);
    Queue::fake([QualifyLeadWithAi::class, RescoreLeadHistory::class]);
    Mail::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'America/Bogota'));
    $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
    $this->dispatcher = FakeMessageDispatcher::install();
    $this->connection = captureIn($this->ws, fn () => OAuthConnection::query()->create([
        'workspace_id' => $this->ws->id, 'provider' => 'meta', 'subject' => '', 'status' => 'active', 'external_id' => '777', 'account_name' => 'Clínica Sonrisa SAS',
        'scopes' => (array) config('igr-capture.meta_lead_scopes'), 'credentials' => ['access_token' => 'EAAsys-usuario-sistema'],
    ]));
    $this->source = captureIn($this->ws, fn () => LeadAdSource::query()->create([
        'workspace_id' => $this->ws->id, 'platform' => 'meta', 'external_id' => '5555555', 'name' => 'Clínica Sonrisa', 'secret' => 'EAApagina-secreta',
        'oauth_connection_id' => $this->connection->id,
        'settings' => ['forms' => ['880001' => ['name' => 'Valoración gratis', 'consent' => [['key' => 'optin_whatsapp', 'channel' => 'whatsapp', 'text' => 'Quiero promociones']]]]],
        'created_at' => now()->subDays(40),
    ]));
});

/** Un lead como lo da Meta. */
function recLead(string $id, string $at, string $name, string $phone, string $form = '880001'): array
{
    return ['id' => $id, 'created_time' => CarbonImmutable::parse($at, 'America/Bogota')->utc()->format('Y-m-d\TH:i:sO'), 'form_id' => $form, 'platform' => 'fb',
        'ad_id' => '12020', 'campaign_id' => '12030', 'campaign_name' => 'Valoración gratis',
        'field_data' => [['name' => 'full_name', 'values' => [$name]], ['name' => 'phone_number', 'values' => [$phone]], ['name' => 'mensaje', 'values' => ['¿Cuánto cuesta?']]],
        'custom_disclaimer_responses' => [['checkbox_key' => 'optin_whatsapp', 'is_checked' => '1']]];
}

/**
 * Meta con esos leads por formulario (los devuelve de a 2 por página). `$deny`: responde sin permiso.
 *
 * @param  array<string, list<array<string, mixed>>>  $forms
 */
function recMeta(object $test, array $forms, bool $deny = false): void
{
    $leads = collect($forms)->flatten(1)->keyBy('id');
    $test->refake(['graph.test/*' => function (Request $r) use ($forms, $leads, $deny) {
        $path = (string) preg_replace('#^/v27\.0/#', '', (string) parse_url($r->url(), PHP_URL_PATH));
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        if ($path === '5555555/subscribed_apps') {
            return $r->method() === 'GET' ? Http::response(['data' => []]) : Http::response(['success' => true]);
        }
        if ($deny) {
            return Http::response(['error' => ['code' => 200, 'message' => '(#200) Requires leads_retrieval permission']], 403);
        }
        if ($path === '5555555/leadgen_forms') {
            return Http::response(['data' => array_map(fn ($id) => ['id' => (string) $id, 'name' => 'Valoración gratis', 'status' => 'ACTIVE', 'questions' => []], array_keys($forms))]);
        }
        if (preg_match('#^(\d+)/leads$#', $path, $m) === 1) {
            $from = (int) ($q['after'] ?? 0);
            $page = array_slice($forms[$m[1]] ?? [], $from, 2);

            return Http::response(['data' => array_map(fn ($l) => array_intersect_key($l, ['id' => 1, 'created_time' => 1, 'ad_id' => 1]), $page)]
                + (count($forms[$m[1]] ?? []) > $from + 2 ? ['paging' => ['cursors' => ['after' => (string) ($from + 2)], 'next' => 'https://graph.test/sigue']] : []));
        }

        return isset($leads[$path]) ? Http::response($leads[$path]) : Http::response(['name' => 'Valoración gratis', 'questions' => []]);
    }]);
}

function recUrl(object $test, string $form = '880001'): string
{
    return "{$test->api}/capture/lead-ads/sources/{$test->source->publicId()}/forms/{$form}/recover";
}

it('«Traer los que faltan» trae solo los que no están, con su fecha real, marcados y sin bienvenida, avisos ni IA', function () {
    $here = recLead('9001', '2026-12-01 09:00', 'Ana Ruiz', '+573001110001');
    recMeta($this, ['880001' => [
        recLead('9004', '2026-12-10 09:55', 'Acaba de llegar', '+573001110004'), // su aviso puede venir en camino
        recLead('9003', '2026-11-20 08:00', 'Luis Díaz', '+573001110003'),
        $here,
        recLead('9002', '2026-10-05 18:30', 'Marta Gil', '+573001110002'),
        recLead('8000', '2026-08-01 10:00', 'Muy viejo', '+573001110009'),
    ]]);
    app(ReceiveAdLead::class)->handle($this->source, '9001', ['form_id' => '880001'], at: CarbonImmutable::parse($here['created_time']));
    $this->travel(5)->seconds();
    $events = captureEvents();
    $notices = captureIn($this->ws, fn () => Notice::query()->count());

    $this->actingAs($this->owner)->postJson(recUrl($this))->assertStatus(202)->assertJsonPath('recover.status', 'done')->assertJsonPath('recover.found', 2)->assertJsonPath('recover.more', false);

    $rows = captureIn($this->ws, fn () => LeadAdLead::query()->orderBy('external_id')->get());
    expect($rows->pluck('external_id')->all())->toBe(['9001', '9002', '9003'])->and($rows->pluck('recovered')->all())->toBe([false, true, true])
        ->and($rows->pluck('status')->unique()->all())->toBe(['processed']);
    $lead = captureIn($this->ws, fn () => Lead::query()->findOrFail($rows[1]->lead_id));
    $real = '2026-10-05 23:30:00';
    expect($lead->created_at->utc()->toDateTimeString())->toBe($real)->and($lead->last_activity_at->utc()->toDateTimeString())->toBe($real)
        ->and($lead->stage_changed_at->utc()->toDateTimeString())->toBe($real)->and($lead->source['recovered'])->toBe('1');
    $contact = captureIn($this->ws, fn () => Contact::query()->findOrFail($rows[1]->contact_id));
    expect($contact->first_name)->toBe('Marta')->and($contact->first_seen_at->utc()->toDateTimeString())->toBe($real);
    // El permiso de WhatsApp queda con su fecha y su prueba.
    $consent = DB::table('contact_consents')->where('contact_id', $contact->id)->sole();
    expect($consent->status)->toBe('granted')->and($consent->granted_at)->toBe($real);

    // Nada se dispara: ni automatizaciones, ni webhooks, ni avisos, ni IA.
    expect(collect($events)->map(fn ($e) => $e->event)->all())->toBe([])->and($this->dispatcher->dispatched)->toBe([])
        ->and(captureIn($this->ws, fn () => Notice::query()->count()))->toBe($notices);
    Queue::assertPushed(QualifyLeadWithAi::class, 1); // solo la del que llegó por su aviso
    // El evento sí queda escrito, con su fecha, para los reportes.
    $written = $this->chRows($this->ws, "SELECT toString(occurred_at) AS at FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'lead.created' AND contact_id = {contact:String}", ['contact' => $contact->id]);
    expect($written)->toHaveCount(1)->and($written[0]['at'])->toStartWith($real);

    $list = collect($this->actingAs($this->owner)->getJson("{$this->api}/capture/lead-ads/leads")->assertOk()->json('data'));
    // Arriba en la lista, aunque su fecha sea vieja.
    expect($list->pluck('recovered')->all())->toBe([true, true, false]);
    $this->actingAs($this->owner)->getJson("{$this->api}/leads/{$lead->publicId()}")->assertOk()->assertJsonPath('source.is_recovered', true);
    expect(DB::table('audit_logs')->where('action', 'lead_ads.recover_started')->count())->toBe(1);

    // Otra vez: ya no falta ninguno.
    $this->actingAs($this->owner)->postJson(recUrl($this))->assertStatus(202)->assertJsonPath('recover.found', 0);
    $this->actingAs($this->owner)->getJson(recUrl($this))->assertOk()->assertJsonPath('recover.status', 'done');
    expect(captureIn($this->ws, fn () => LeadAdLead::query()->count()))->toBe(3)
        ->and($this->actingAs($this->owner)->getJson("{$this->api}/capture/lead-ads/sources/{$this->source->publicId()}/forms")->json('data.0.recover.found'))->toBe(0);
});

it('vuelve a leer los que habían fallado, y no toca una venta que se cerró después de ese formulario', function () {
    captureIn($this->ws, function () {
        $contact = Contact::query()->create(['workspace_id' => $this->ws->id, 'phone' => '+573001110003', 'phone_bidx' => BlindIndex::phone($this->ws->id, '+573001110003'), 'first_name' => 'Luis']);
        DB::table('contact_identities')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => $contact->id, 'type' => 'phone_hash',
            'value' => BlindIndex::phone($this->ws->id, '+573001110003'), 'first_seen_at' => now(), 'last_seen_at' => now()]);
        $this->won = app(LeadIntake::class)->capture(new LeadIntakeInput($this->ws->id, $contact->id, 'manual'));
        Lead::query()->findOrFail($this->won)->forceFill(['won_at' => now()->subDays(5), 'stage' => 'won'])->save();
    });
    recMeta($this, ['880001' => []], deny: true);
    $row = app(ReceiveAdLead::class)->handle($this->source, '9003', ['form_id' => '880001'], at: CarbonImmutable::parse('2026-11-20 08:00', 'America/Bogota'));
    expect($row->fresh()->status)->toBe('failed');

    recMeta($this, ['880001' => [recLead('9003', '2026-11-20 08:00', 'Luis Díaz', '+573001110003')]]);
    $this->actingAs($this->owner)->postJson(recUrl($this))->assertStatus(202)->assertJsonPath('recover.found', 1);
    $row->refresh();
    expect($row->status)->toBe('processed')->and($row->recovered)->toBeTrue()->and($row->lead_id)->toBe($this->won)
        ->and(captureIn($this->ws, fn () => Lead::query()->count()))->toBe(1);
});

it('si esa persona ya tiene un lead abierto, se suma a ese sin avisar ni moverlo de fecha', function () {
    recMeta($this, ['880001' => [recLead('9003', '2026-11-20 08:00', 'Luis Díaz', '+573001110003')]]);
    app(ReceiveAdLead::class)->handle($this->source, '9003', ['form_id' => '880001'], at: now()->toImmutable());
    $lead = captureIn($this->ws, fn () => Lead::query()->sole());
    $activity = $lead->last_activity_at->toIso8601String();
    $this->travel(2)->days();
    recMeta($this, ['880001' => [recLead('9002', '2026-10-05 18:30', 'Luis Díaz', '+573001110003')]]);

    $this->actingAs($this->owner)->postJson(recUrl($this))->assertStatus(202)->assertJsonPath('recover.found', 1);
    $lead->refresh();
    $intake = captureIn($this->ws, fn () => LeadActivity::query()->where('lead_id', $lead->id)->where('kind', 'intake')->sole());
    expect($lead->last_activity_at->toIso8601String())->toBe($activity)->and($lead->source)->not->toHaveKey('recovered')
        ->and($intake->created_at->utc()->toDateTimeString())->toBe('2026-10-05 23:30:00');
    Queue::assertPushed(QualifyLeadWithAi::class, 1);
});

it('no trae a quien pidió borrar sus datos, y no lo vuelve a intentar', function () {
    captureIn($this->ws, fn () => Suppression::add($this->ws->id, 'whatsapp', BlindIndex::phone($this->ws->id, '+573001110002'), Suppression::ERASED));
    recMeta($this, ['880001' => [recLead('9002', '2026-10-05 18:30', 'Marta Gil', '+573001110002')]]);
    $this->actingAs($this->owner)->postJson(recUrl($this))->assertStatus(202);
    $row = captureIn($this->ws, fn () => LeadAdLead::query()->sole());
    expect($row->status)->toBe('skipped')->and($row->data)->toBeNull()->and($row->error)->toContain('pidió borrar sus datos')
        ->and(captureIn($this->ws, fn () => Contact::query()->count() + Lead::query()->count()))->toBe(0);
    $this->actingAs($this->owner)->postJson(recUrl($this))->assertStatus(202)->assertJsonPath('recover.found', 0);
});

it('la revisión diaria trae los que faltaron, avisa una vez al equipo y deja bien la página que ya se puede leer', function () {
    recMeta($this, ['880001' => [recLead('9101', '2026-11-28 09:00', 'Ana Ruiz', '+573001110001'), recLead('9002', '2026-11-20 18:30', 'Antes del último que llegó', '+573001110002')],
        '880002' => [recLead('9102', '2026-12-09 09:00', 'Luis Díaz', '+573001110003', '880002')]]);
    $this->source->forceFill(['status' => 'error', 'last_error' => 'Meta no deja leer', 'last_lead_at' => now()->subDays(15)])->save();

    $this->artisan('igr:lead-ads:recover')->assertSuccessful();
    expect(captureIn($this->ws, fn () => LeadAdLead::query()->orderBy('external_id')->pluck('external_id')->all()))->toBe(['9101', '9102']);
    $source = LeadAdSource::withoutWorkspaceScope()->sole();
    expect($source->status)->toBe('active')->and($source->last_error)->toBeNull()->and($source->checked_at)->not->toBeNull()
        ->and($source->last_lead_at->utc()->toDateTimeString())->toBe('2026-12-09 14:00:00');
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '5555555/subscribed_apps'));
    $notice = captureIn($this->ws, fn () => Notice::query()->where('user_id', $this->owner->id)->get());
    expect($notice->pluck('title')->all())->toBe(['Recuperamos 2 leads de tus anuncios']);

    // Al día siguiente mira desde la última revisión, con un día de más.
    $this->travel(1)->days();
    $this->artisan('igr:lead-ads:recover')->assertSuccessful();
    $filter = collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn (Request $r) => str_contains($r->url(), '/880001/leads'))->last();
    expect(json_decode($filter->data()['filtering'], true)[0])->toBe(['field' => 'time_created', 'operator' => 'GREATER_THAN', 'value' => $source->checked_at->copy()->subDay()->getTimestamp()])
        ->and(captureIn($this->ws, fn () => LeadAdLead::query()->count()))->toBe(2);
});

it('un formulario de otra página, un rol sin permiso u otro espacio de trabajo no traen nada, y el motivo de Meta se ve', function () {
    recMeta($this, ['880001' => []]);
    $this->actingAs($this->owner)->postJson(recUrl($this, '999999'))->assertNotFound();
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Marketing))->postJson(recUrl($this))->assertForbidden();
    $other = $this->userWith2fa();
    $ws = $this->workspaceFor($other, 'Otro negocio');
    $this->actingAs($other)->postJson("/api/w/{$ws->publicId()}/capture/lead-ads/sources/{$this->source->publicId()}/forms/880001/recover")->assertNotFound();

    recMeta($this, ['880001' => []], deny: true);
    $res = $this->actingAs($this->owner)->postJson(recUrl($this))->assertUnprocessable();
    expect($res->json('message'))->toContain('Meta no deja leer los clientes potenciales')->not->toContain('EAA');
});

it('cuando una página deja de traer leads, el equipo recibe un solo aviso con el motivo', function () {
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    recMeta($this, ['880001' => []], deny: true);
    foreach (['9201', '9202'] as $id) {
        app(ReceiveAdLead::class)->handle($this->source, $id, ['form_id' => '880001']);
    }
    expect(LeadAdSource::withoutWorkspaceScope()->sole()->status)->toBe('error');
    Mail::assertSent(ConnectionAlertMail::class, 2); // dueño y administración, una vez
    Mail::assertSent(ConnectionAlertMail::class, function (ConnectionAlertMail $m) use ($admin) {
        $html = $m->render();

        return $m->state === 'lead_ads' && $m->hasTo($admin->email) && str_ends_with($m->url, '/leads-de-anuncios')
            && str_contains($html, 'Dejaron de llegar los leads') && str_contains($html, 'Meta no deja leer') && ! str_contains($html, 'EAA');
    });
    $problems = $this->actingAs($this->owner)->getJson("{$this->api}/connections/alerts")->assertOk()->json('data');
    expect($problems)->toHaveCount(1)->and($problems[0])->toMatchArray(['kind' => 'leads', 'provider' => 'meta', 'state' => ConnectionAlerts::LEADS, 'name' => 'Clínica Sonrisa']);

    // Un lead que se deja leer la vuelve a dejar bien.
    recMeta($this, ['880001' => [recLead('9203', '2026-12-10 09:59', 'Ana Ruiz', '+573001110001')]]);
    app(ReceiveAdLead::class)->handle($this->source, '9203', ['form_id' => '880001']);
    expect(LeadAdSource::withoutWorkspaceScope()->sole()->status)->toBe('active')
        ->and($this->actingAs($this->owner)->getJson("{$this->api}/connections/alerts")->json('data'))->toBe([]);
});

it('si vuelve a fallar antes de una hora, el aviso sale cuando pasa la hora, una vez, y si ya funciona no sale', function () {
    $fails = function (string $id): void {
        recMeta($this, ['880001' => []], deny: true);
        app(ReceiveAdLead::class)->handle($this->source->refresh(), $id, ['form_id' => '880001']);
    };
    $works = function (string $id): void {
        recMeta($this, ['880001' => [recLead($id, '2026-12-10 09:59', 'Ana Ruiz', '+573001110001')]]);
        app(ReceiveAdLead::class)->handle($this->source->refresh(), $id, ['form_id' => '880001']);
    };
    $fails('9301');
    Mail::assertSent(ConnectionAlertMail::class, 1);
    $works('9302');
    $this->travel(20)->minutes();
    $fails('9303');
    $fails('9304');
    Mail::assertSent(ConnectionAlertMail::class, 1); // ya salió uno hace veinte minutos
    $this->travel(45)->minutes();
    $fails('9305');
    $fails('9306');
    Mail::assertSent(ConnectionAlertMail::class, 2);
    $this->travel(2)->hours();
    $fails('9307');
    Mail::assertSent(ConnectionAlertMail::class, 2); // sigue igual: ya se sabe

    // El que quedó pendiente y se arregló solo no sale después.
    $works('9308');
    $fails('9309');
    Mail::assertSent(ConnectionAlertMail::class, 3);
    $works('9310');
    $fails('9311');
    $works('9312');
    $this->travel(2)->hours();
    Mail::assertSent(ConnectionAlertMail::class, 3);
    expect(LeadAdSource::withoutWorkspaceScope()->sole()->status)->toBe('active');
});

it('con la conexión caída no sale otro aviso por la página, y una apagada a propósito no pasa a error', function () {
    recMeta($this, ['880001' => []], deny: true);
    $this->connection->forceFill(['status' => 'revoked'])->save();
    app(ReceiveAdLead::class)->handle($this->source, '9201', ['form_id' => '880001']);
    Mail::assertNotSent(ConnectionAlertMail::class);
    expect(LeadAdSource::withoutWorkspaceScope()->sole()->status)->toBe('error');

    $this->source->refresh()->forceFill(['status' => 'disabled'])->save();
    captureIn($this->ws, fn () => LeadAdLead::query()->update(['status' => 'received']));
    ProcessAdLead::dispatchSync($this->ws->id, LeadAdLead::withoutWorkspaceScope()->sole()->id);
    expect(LeadAdSource::withoutWorkspaceScope()->sole()->status)->toBe('disabled');
});
