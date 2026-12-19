<?php

use App\Domain\Consent\Actions\RecordConsent;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Measurement\Audiences\Jobs\SyncAudienceJob;
use App\Domain\Measurement\Audiences\Models\AudienceMember;
use App\Domain\Measurement\Audiences\Models\AudienceSync;
use App\Domain\Measurement\Conversions\ErrorTranslator;
use App\Domain\Measurement\Enums\DestinationMode;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

// M06, Fase 3: segmento → audiencias de Meta, Google y TikTok, solo con hashes y respetando el consentimiento.
beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws->fresh(), $fn);
    $this->segment = ($this->in)(fn () => Segment::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Clientes VIP', 'kind' => 'static', 'member_count' => 0]));
    $this->api = '/api/w/'.$this->ws->publicId().'/measurement/audiences';
});

function audiencesDestination($test, Platform $platform, array $config): AdDestination
{
    return ($test->in)(fn () => AdDestination::query()->create(['workspace_id' => $test->ws->id, 'platform' => $platform, 'name' => $platform->label(), 'config' => $config, 'mode' => DestinationMode::ServerOnly, 'status' => 'active']));
}

function audiencesMember($test, array $attributes, ?Segment $segment = null): Contact
{
    $contact = ($test->in)(fn () => Contact::query()->create($attributes + ['workspace_id' => $test->ws->id]));
    DB::table('segment_memberships')->insert(['segment_id' => ($segment ?? $test->segment)->id, 'contact_id' => $contact->id, 'workspace_id' => $test->ws->id, 'entered_at' => now()]);

    return $contact;
}

function audiencesSync($test, AdDestination $destination, string $purpose = 'target'): AudienceSync
{
    return ($test->in)(fn () => AudienceSync::query()->create(['workspace_id' => $test->ws->id, 'segment_id' => $test->segment->id, 'destination_id' => $destination->id, 'name' => 'IG · Clientes VIP', 'purpose' => $purpose]));
}

function audiencesConsent($test, Contact $contact, string $action): void
{
    ($test->in)(fn () => app(RecordConsent::class)->handle($test->ws->fresh(), $contact->id, 'ads', 'marketing', $action, 'admin', null, now()));
}

function audiencesMeta(): array
{
    return ['ad_account_id' => '1234567', 'ads_access_token' => 'EAAB-token'];
}

it('sube solo hashes a Meta, saca a quien salió del segmento y actualiza a quien cambió de correo', function () {
    $sha = fn (string $v) => hash('sha256', $v);
    $ana = audiencesMember($this, ['email' => ' Ana@Ejemplo.com ', 'phone' => '+573001234567', 'country' => 'CO']);
    $leo = audiencesMember($this, ['phone' => '+573109998877']);
    audiencesMember($this, ['first_name' => 'Sin datos']);
    $no = audiencesMember($this, ['email' => 'no@ejemplo.com']);
    audiencesConsent($this, $no, 'revoked');
    $sync = audiencesSync($this, audiencesDestination($this, Platform::Meta, audiencesMeta()));
    Http::fake([
        'graph.facebook.com/*/act_1234567/customaudiences' => Http::response(['id' => '23850001']),
        'graph.facebook.com/*/23850001/users' => Http::response(['audience_id' => '23850001', 'num_received' => 2]),
    ]);

    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();
    $sync->refresh();
    expect($sync->status)->toBe('active')->and($sync->platform_audience_id)->toBe('23850001')
        ->and($sync->members_count)->toBe(2)->and($sync->last_added)->toBe(2)->and($sync->skipped_no_consent)->toBe(1)->and($sync->last_error)->toBeNull();
    $added = Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/users') && $r->method() === 'POST')->values();
    expect($added)->toHaveCount(1);
    $payload = $added[0][0]->data()['payload'];
    expect($payload['schema'])->toBe(['EMAIL', 'PHONE'])
        ->and($payload['data'])->toContain([$sha('ana@ejemplo.com'), $sha('573001234567')])
        ->and($payload['data'])->toContain(['', $sha('573109998877')]);
    Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->body(), 'ejemplo.com') || str_contains($r->body(), '3001234567'));
    // Lo enviado queda cifrado en reposo.
    expect(DB::table('audience_members')->where('contact_id', $ana->id)->value('identifiers'))->not->toContain($sha('ana@ejemplo.com'))
        ->and(AudienceMember::query()->where('contact_id', $ana->id)->first()->identifiers)->toBe(['email' => $sha('ana@ejemplo.com'), 'phone' => $sha('573001234567')]);

    // Leo sale del segmento y Ana cambia de correo.
    DB::table('segment_memberships')->where('contact_id', $leo->id)->delete();
    ($this->in)(fn () => Contact::query()->whereKey($ana->id)->first()->forceFill(['email' => 'ana.nueva@ejemplo.com'])->save());
    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();

    $removed = Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/users') && $r->method() === 'DELETE')->values();
    expect($removed)->toHaveCount(1);
    $gone = $removed[0][0]->data()['payload']['data'];
    expect($gone)->toHaveCount(2)->toContain(['', $sha('573109998877')])->toContain([$sha('ana@ejemplo.com'), $sha('573001234567')]);
    $reAdded = Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/users') && $r->method() === 'POST')->values();
    expect($reAdded)->toHaveCount(2)->and($reAdded[1][0]->data()['payload']['data'])->toBe([[$sha('ana.nueva@ejemplo.com'), $sha('573001234567')]]);
    $sync->refresh();
    expect($sync->members_count)->toBe(1)->and($sync->last_removed)->toBe(2)->and($sync->last_added)->toBe(1)
        ->and(Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'customaudiences'))->values())->toHaveCount(1); // la audiencia se crea una sola vez
});

it('en modo estricto solo sube a quien dio consentimiento de anuncios', function () {
    $this->ws->forceFill(['settings' => ['consent_mode' => 'strict'] + ($this->ws->settings ?? [])])->save();
    $yes = audiencesMember($this, ['email' => 'si@ejemplo.com']);
    audiencesMember($this, ['email' => 'callado@ejemplo.com']);
    audiencesConsent($this, $yes, 'granted');
    $sync = audiencesSync($this, audiencesDestination($this, Platform::Meta, audiencesMeta()));
    Http::fake(['*customaudiences' => Http::response(['id' => '777']), '*/users' => Http::response(['num_received' => 1])]);

    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();
    expect($sync->refresh()->members_count)->toBe(1)->and($sync->skipped_no_consent)->toBe(1);
    $data = Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/users'))->values()[0][0]->data()['payload']['data'];
    expect($data)->toBe([[hash('sha256', 'si@ejemplo.com'), '']]);
});

it('envía las altas por lotes', function () {
    config(['igr-audiences.batch_size.meta' => 2]);
    foreach (range(1, 5) as $i) {
        audiencesMember($this, ['email' => "persona{$i}@ejemplo.com"]);
    }
    $sync = audiencesSync($this, audiencesDestination($this, Platform::Meta, audiencesMeta()));
    Http::fake(['*customaudiences' => Http::response(['id' => '777']), '*/users' => Http::response(['num_received' => 2])]);
    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();
    $calls = Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/users'))->values();
    expect($calls)->toHaveCount(3)->and(array_map(fn ($c) => count($c[0]->data()['payload']['data']), $calls->all()))->toBe([2, 2, 1])
        ->and($sync->refresh()->members_count)->toBe(5);
});

it('compara lo ya enviado por páginas: saca y agrega por lotes y no repite a quien sigue igual', function () {
    config(['igr-audiences.batch_size.meta' => 2, 'igr-audiences.compare_page' => 2]);
    $people = [];
    foreach (range(1, 6) as $i) {
        $people[$i] = audiencesMember($this, ['email' => "persona{$i}@ejemplo.com"]);
    }
    $sync = audiencesSync($this, audiencesDestination($this, Platform::Meta, audiencesMeta()));
    Http::fake(['*customaudiences' => Http::response(['id' => '777']), '*/users' => Http::response(['num_received' => 2])]);
    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();
    expect($sync->refresh()->members_count)->toBe(6);

    // Salen 1 y 4, la 2 cambia de correo y llega una persona nueva; 3, 5 y 6 siguen igual.
    DB::table('segment_memberships')->whereIn('contact_id', [$people[1]->id, $people[4]->id])->delete();
    ($this->in)(fn () => Contact::query()->whereKey($people[2]->id)->first()->forceFill(['email' => 'persona2.nueva@ejemplo.com'])->save());
    audiencesMember($this, ['email' => 'persona7@ejemplo.com']);
    $users = fn () => Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/users'))->values();
    $before = $users()->count();
    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();

    $calls = $users()->slice($before)->values();
    $sizes = fn (string $method) => $calls->filter(fn ($c) => $c[0]->method() === $method)->map(fn ($c) => count($c[0]->data()['payload']['data']))->values()->all();
    $sent = $calls->filter(fn ($c) => $c[0]->method() === 'POST')->flatMap(fn ($c) => array_column($c[0]->data()['payload']['data'], 0))->all();
    expect($sizes('DELETE'))->toBe([2, 1])
        ->and($sizes('POST'))->toBe([2])
        ->and($sent)->toEqualCanonicalizing([hash('sha256', 'persona2.nueva@ejemplo.com'), hash('sha256', 'persona7@ejemplo.com')]);
    $sync->refresh();
    expect($sync->members_count)->toBe(5)->and($sync->last_removed)->toBe(3)->and($sync->last_added)->toBe(2)
        ->and(AudienceMember::query()->where('audience_sync_id', $sync->id)->count())->toBe(5);

    // Sin cambios: ni bajas ni altas.
    $before = Http::recorded()->count();
    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();
    expect(Http::recorded()->count())->toBe($before)->and($sync->refresh()->last_added)->toBe(0)->and($sync->last_removed)->toBe(0)
        ->and($sync->members_count)->toBe(5);
});

it('crea la lista de Customer Match y sube los miembros por la Data Manager API', function () {
    audiencesMember($this, ['email' => 'ana@ejemplo.com', 'phone' => '+573001234567']);
    $sync = audiencesSync($this, audiencesDestination($this, Platform::Google, [
        'ads_customer_id' => '123-456-7890', 'ads_login_customer_id' => '999-000-1111', 'ads_developer_token' => 'dev', 'oauth_client_id' => 'cid', 'oauth_client_secret' => 'sec', 'oauth_refresh_token' => 'ref',
    ]), 'lookalike_seed');
    Http::fake([
        'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29', 'expires_in' => 3600]),
        'googleads.googleapis.com/*/customers/1234567890/userLists:mutate' => Http::response(['results' => [['resourceName' => 'customers/1234567890/userLists/555']]]),
        'datamanager.googleapis.com/v1/audienceMembers:ingest' => Http::response(['requestId' => 'r1']),
    ]);
    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();

    expect($sync->refresh()->platform_audience_id)->toBe('555')->and($sync->members_count)->toBe(1);
    $create = Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'userLists:mutate'))->values()[0][0];
    expect($create->header('login-customer-id'))->toBe(['9990001111'])
        ->and($create->data()['operations'][0]['create']['crmBasedUserList'])->toBe(['uploadKeyType' => 'CONTACT_INFO'])
        // 540 días es el máximo de Customer Match; más es RangeError.TOO_HIGH y la lista no se crea (0.69.8).
        ->and($create->data()['operations'][0]['create']['membershipLifeSpan'])->toBe(540);
    $ingest = Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'audienceMembers:ingest'))->values()[0][0]->data();
    // Con una cuenta de administrador (MCC), la que da el acceso va en loginAccount (0.69.8).
    expect($ingest['destinations'][0])->toBe([
        'operatingAccount' => ['accountType' => 'GOOGLE_ADS', 'accountId' => '1234567890'],
        'loginAccount' => ['accountType' => 'GOOGLE_ADS', 'accountId' => '9990001111'],
        'productDestinationId' => '555',
    ])
        ->and($ingest['audienceMembers'][0]['userData']['userIdentifiers'])->toBe([['emailAddress' => hash('sha256', 'ana@ejemplo.com')], ['phoneNumber' => hash('sha256', '+573001234567')]])
        ->and($ingest['encoding'])->toBe('HEX')->and($ingest['consent'])->toBe(['adUserData' => 'CONSENT_GRANTED', 'adPersonalization' => 'CONSENT_GRANTED']);
});

it('Google (0.69.8): vuelve a subir a quien lleva 180 días en la lista, un Gmail va sin puntos ni «+» y los términos de Customer Match se dicen en palabras', function () {
    audiencesMember($this, ['email' => 'Ana.Maria+tienda@Gmail.com']);
    $sync = audiencesSync($this, audiencesDestination($this, Platform::Google, [
        'ads_customer_id' => '123-456-7890', 'oauth_client_id' => 'cid', 'oauth_client_secret' => 'sec', 'oauth_refresh_token' => 'ref',
    ]));
    ($this->in)(fn () => $sync->forceFill(['platform_audience_id' => '555'])->save());
    $terms = false;
    Http::fake([
        'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29', 'expires_in' => 3600]),
        'datamanager.googleapis.com/v1/audienceMembers:ingest' => function () use (&$terms) {
            return $terms
                ? Http::response(['error' => ['code' => 400, 'status' => 'INVALID_ARGUMENT', 'message' => 'There was a problem with the request.', 'details' => [
                    ['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'reason' => 'INVALID_ARGUMENT', 'domain' => 'datamanager.googleapis.com'],
                    ['@type' => 'type.googleapis.com/google.rpc.BadRequest', 'fieldViolations' => [['field' => 'terms_of_service', 'description' => 'Terms not accepted.', 'reason' => 'TERMS_AND_CONDITIONS_NOT_SIGNED']]],
                ]]], 400)
                : Http::response(['requestId' => 'r1']);
        },
    ]);
    $ingests = fn () => Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'audienceMembers:ingest'))->values();

    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();
    expect($ingests())->toHaveCount(1)
        ->and($ingests()[0][0]->data()['audienceMembers'][0]['userData']['userIdentifiers'])->toBe([['emailAddress' => hash('sha256', 'anamaria@gmail.com')]]);

    // A los 100 días sigue en la lista: no se vuelve a subir.
    $this->travel(100)->days();
    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();
    expect($ingests())->toHaveCount(1);

    // A los 181 días se vuelve a subir, sin contarla dos veces, y su fecha queda al día.
    $this->travel(81)->days();
    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();
    $member = ($this->in)(fn () => AudienceMember::query()->where('audience_sync_id', $sync->id)->sole());
    expect($ingests())->toHaveCount(2)
        ->and($sync->refresh()->members_count)->toBe(1)->and($sync->last_added)->toBe(0)
        ->and($member->synced_at->isToday())->toBeTrue();

    // Sin los términos de Customer Match aceptados, la audiencia dice qué hacer.
    $this->travel(181)->days();
    $terms = true;
    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();
    expect($sync->refresh()->status)->toBe('error')->and($sync->last_error)->toContain('Customer Match')->and($sync->last_error)->toContain('Google Ads');
});

it('Google (0.69.8): si Google no responde al renovar el acceso, la audiencia no queda rota y se reintenta', function () {
    audiencesMember($this, ['email' => 'ana@ejemplo.com']);
    $sync = audiencesSync($this, audiencesDestination($this, Platform::Google, [
        'ads_customer_id' => '123-456-7890', 'oauth_client_id' => 'cid', 'oauth_client_secret' => 'sec', 'oauth_refresh_token' => 'ref',
    ]));
    ($this->in)(fn () => $sync->forceFill(['platform_audience_id' => '555', 'status' => 'active'])->save());
    Http::fake([
        'oauth2.googleapis.com/token' => Http::sequence()
            ->push(['error' => 'backend_error'], 503)
            ->push(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'], 400),
    ]);

    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();
    expect($sync->refresh()->status)->toBe('active')->and($sync->last_error)->toContain('Se reintenta solo');

    // Un acceso revocado sí pide volver a autorizar.
    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();
    expect($sync->refresh()->status)->toBe('error')->and($sync->last_error)->toContain('invalid_grant')->and($sync->last_error)->toContain('Vuelve a autorizar');
    Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'datamanager.googleapis.com'));
});

it('explica en español los errores de la plataforma y lo que falta en el destino', function () {
    audiencesMember($this, ['email' => 'ana@ejemplo.com']);
    config(['igr-audiences.tiktok.min_members' => 1]);
    $tiktok = audiencesSync($this, audiencesDestination($this, Platform::TikTok, ['advertiser_id' => '700', 'ads_access_token' => 'tt']));
    Http::fake(['business-api.tiktok.com/*' => Http::response(['code' => 40105, 'message' => 'Access token is invalid'])]);
    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();
    expect($tiktok->refresh()->status)->toBe('error')->and($tiktok->last_error)->toContain('no aceptó el token de acceso');

    ($this->in)(fn () => $tiktok->delete());
    $meta = audiencesSync($this, audiencesDestination($this, Platform::Meta, ['dataset_id' => '1', 'access_token' => 'x']));
    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();
    expect($meta->refresh()->status)->toBe('error')->and($meta->last_error)->toContain('cuenta publicitaria');

    // Un límite temporal no rompe la audiencia: queda el mensaje y se reintenta.
    $ok = audiencesDestination($this, Platform::Meta, audiencesMeta());
    ($this->in)(fn () => $meta->forceFill(['destination_id' => $ok->id, 'status' => 'active', 'platform_audience_id' => '900'])->save());
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 17, 'message' => 'User request limit reached']], 400)]);
    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();
    expect($meta->refresh()->status)->toBe('active')->and($meta->last_error)->toContain('limitó temporalmente');
});

it('saca a la persona de las audiencias en cuanto revoca el consentimiento de anuncios', function () {
    $this->useIngestInfrastructure();
    $ana = audiencesMember($this, ['email' => 'ana@ejemplo.com']);
    $sync = audiencesSync($this, audiencesDestination($this, Platform::Meta, audiencesMeta()));
    Http::fake(['*customaudiences' => Http::response(['id' => '777']), '*/users' => Http::response(['num_received' => 1])]);
    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();
    expect($sync->refresh()->members_count)->toBe(1);

    audiencesConsent($this, $ana, 'revoked');
    $removed = Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/users') && $r->method() === 'DELETE')->values();
    expect($removed)->toHaveCount(1)->and($removed[0][0]->data()['payload']['data'])->toBe([[hash('sha256', 'ana@ejemplo.com'), '']])
        ->and(AudienceMember::query()->where('audience_sync_id', $sync->id)->count())->toBe(0)
        ->and($sync->refresh()->members_count)->toBe(0);
});

it('crea audiencias desde el panel con atajos, con permisos y sin ver las de otro espacio de trabajo', function () {
    Bus::fake();
    $meta = audiencesDestination($this, Platform::Meta, audiencesMeta());
    $tiktok = audiencesDestination($this, Platform::TikTok, ['pixel_code' => 'C1', 'access_token' => 't']);
    $index = $this->actingAs($this->owner)->getJson($this->api)->assertOk();
    expect($index->json('consent_rule'))->toBe('unless_revoked')
        ->and($index->json('destinations.1.missing'))->toContain('ID del anunciante')
        ->and($index->json('presets.*.key'))->toBe(['recent_buyers_exclusion', 'high_value_seed', 'at_risk_reactivation']);

    $created = $this->actingAs($this->owner)->postJson($this->api, ['destination_id' => $meta->publicId(), 'preset' => 'recent_buyers_exclusion'])->assertCreated();
    expect($created->json('purpose'))->toBe('exclusion')->and($created->json('segment.name'))->toBe('Compraron en los últimos 30 días')->and($created->json('status'))->toBe('pending');
    Bus::assertDispatched(SyncAudienceJob::class);
    // El mismo segmento al mismo destino no se repite.
    $this->actingAs($this->owner)->postJson($this->api, ['destination_id' => $meta->publicId(), 'preset' => 'recent_buyers_exclusion'])->assertStatus(422);
    $seed = $this->actingAs($this->owner)->postJson($this->api, ['destination_id' => $tiktok->publicId(), 'preset' => 'high_value_seed'])->assertCreated();
    expect($seed->json('segment.name'))->toBe('Campeones')->and($seed->json('purpose'))->toBe('lookalike_seed');
    $custom = $this->actingAs($this->owner)->postJson($this->api, ['destination_id' => $meta->publicId(), 'segment_id' => $this->segment->publicId(), 'name' => 'VIP a Meta'])->assertCreated();

    $id = $custom->json('id');
    $this->actingAs($this->owner)->patchJson("{$this->api}/{$id}", ['status' => 'paused'])->assertOk()->assertJsonPath('status', 'paused')->assertJsonPath('next_sync_at', null);
    $this->actingAs($this->owner)->postJson("{$this->api}/{$id}/sync")->assertStatus(422);
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->getJson($this->api)->assertOk()->assertJsonCount(3, 'data');
    $this->actingAs($viewer)->postJson($this->api, ['destination_id' => $meta->publicId(), 'segment_id' => $this->segment->publicId()])->assertForbidden();
    $this->actingAs($viewer)->deleteJson("{$this->api}/{$id}")->assertForbidden();

    $intruder = $this->userWith2fa();
    $other = $this->workspaceFor($intruder, 'Otra tienda');
    $otherApi = '/api/w/'.$other->publicId().'/measurement/audiences';
    $this->actingAs($intruder)->getJson($this->api)->assertNotFound();
    expect($this->actingAs($intruder)->getJson($otherApi)->json('data'))->toBe([]);
    $this->actingAs($intruder)->deleteJson("{$otherApi}/{$id}")->assertNotFound();
    $this->actingAs($intruder)->postJson($otherApi, ['destination_id' => $meta->publicId(), 'segment_id' => $this->segment->publicId()])->assertStatus(422);

    $this->actingAs($this->owner)->deleteJson("{$this->api}/{$id}")->assertOk();
    expect(($this->in)(fn () => AudienceSync::query()->count()))->toBe(2);
});

/** Las partes de un envío multipart a TikTok, por nombre. */
function audiencesParts(HttpRequest $request): array
{
    $out = [];
    foreach ((array) $request->data() as $part) {
        if (is_array($part) && isset($part['name'])) {
            $out[$part['name']] = (string) $part['contents'];
        }
    }

    return $out;
}

it('TikTok: crea la audiencia con un archivo de clientes y después agrega y quita con APPEND y REMOVE (0.69.7)', function () {
    config(['igr-audiences.tiktok.min_members' => 2]);
    $sha = fn (string $v) => hash('sha256', $v);
    audiencesMember($this, ['email' => ' Ana@Ejemplo.com ', 'phone' => '+573001234567', 'country' => 'CO']);
    $leo = audiencesMember($this, ['phone' => '+573109998877']);
    $sync = audiencesSync($this, audiencesDestination($this, Platform::TikTok, ['advertiser_id' => '700', 'ads_access_token' => 'tt-marketing', 'access_token' => 'tt-pixel']));
    Http::fake([
        'business-api.tiktok.com/open_api/v1.3/dmp/custom_audience/file/upload/' => Http::response(['code' => 0, 'message' => 'OK', 'data' => ['file_path' => 'fp-1']]),
        'business-api.tiktok.com/open_api/v1.3/dmp/custom_audience/create/' => Http::response(['code' => 0, 'message' => 'OK', 'data' => ['custom_audience_id' => '9001']]),
        'business-api.tiktok.com/open_api/v1.3/dmp/custom_audience/update/' => Http::response(['code' => 0, 'message' => 'OK', 'data' => []]),
    ]);

    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();
    expect($sync->refresh()->status)->toBe('active')->and($sync->platform_audience_id)->toBe('9001')->and($sync->members_count)->toBe(2)->and($sync->last_error)->toBeNull();
    $upload = Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), 'file/upload/'))->values()[0][0];
    $parts = audiencesParts($upload);
    $csv = $parts['file'];
    expect($upload->isMultipart())->toBeTrue()->and($upload->header('Access-Token'))->toBe(['tt-marketing'])
        ->and($parts['advertiser_id'])->toBe('700')->and($parts['calculate_type'])->toBe('MULTIPLE_TYPES')->and($parts['file_signature'])->toBe(md5($csv))
        ->and(explode("\n", trim($csv))[0])->toBe('email_SHA256,phone_SHA256')
        ->and(array_slice(explode("\n", trim($csv)), 1))->toEqualCanonicalizing([$sha('ana@ejemplo.com').','.$sha('+573001234567'), ','.$sha('+573109998877')]);
    $create = Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), 'custom_audience/create/'))->values()[0][0]->data();
    expect($create)->toBe(['advertiser_id' => '700', 'custom_audience_name' => 'IG · Clientes VIP', 'file_paths' => ['fp-1'], 'calculate_type' => 'MULTIPLE_TYPES']);
    Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), '/segment/') || str_contains($r->body(), 'ejemplo.com') || str_contains($r->body(), '3001234567'));

    // Leo sale del grupo y Eva entra: un REMOVE y un APPEND, cada uno con su archivo.
    DB::table('segment_memberships')->where('contact_id', $leo->id)->delete();
    audiencesMember($this, ['email' => 'eva@ejemplo.com']);
    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();
    $updates = Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), 'custom_audience/update/'))->values();
    expect($updates)->toHaveCount(2)
        ->and($updates[0][0]->data())->toBe(['advertiser_id' => '700', 'custom_audience_id' => '9001', 'file_paths' => ['fp-1'], 'action' => 'REMOVE'])
        ->and($updates[1][0]->data()['action'])->toBe('APPEND')
        ->and($sync->refresh()->members_count)->toBe(2)->and($sync->last_added)->toBe(1)->and($sync->last_removed)->toBe(1);
    $files = Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), 'file/upload/'))->values();
    expect(audiencesParts($files[1][0])['file'])->toBe("email_SHA256,phone_SHA256\n,".$sha('+573109998877')."\n")
        ->and(audiencesParts($files[2][0])['file'])->toBe("email_SHA256,phone_SHA256\n".$sha('eva@ejemplo.com').",\n");
});

it('TikTok: con menos de 1.000 personas no llama a TikTok, lo dice y vuelve a intentar; un cambio en proceso se reintenta (0.69.7)', function () {
    audiencesMember($this, ['email' => 'ana@ejemplo.com']);
    $sync = audiencesSync($this, audiencesDestination($this, Platform::TikTok, ['advertiser_id' => '700', 'ads_access_token' => 'tt']));
    // Un solo simulador: Laravel usa el primero que coincide, y uno sin reglas contestaría vacío a todo.
    Http::fake([
        '*/file/upload/' => Http::response(['code' => 0, 'data' => ['file_path' => 'fp-2']]),
        '*/custom_audience/update/' => Http::response(['code' => 40002, 'message' => 'Audience is not editable, please check audience status.']),
    ]);
    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();
    Http::assertNothingSent();
    expect($sync->refresh()->status)->toBe('pending')->and($sync->platform_audience_id)->toBeNull()
        ->and($sync->last_error)->toContain('al menos 1.000 personas')->and($sync->last_error)->toContain('tiene 1');

    // El token del Administrador de eventos no sirve para audiencias: hace falta la API de marketing.
    $pixelOnly = audiencesDestination($this, Platform::TikTok, ['advertiser_id' => '700', 'access_token' => 'tt-pixel']);
    ($this->in)(fn () => $sync->forceFill(['destination_id' => $pixelOnly->id])->save());
    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();
    expect($sync->refresh()->last_error)->toContain('API de marketing');

    // TikTok todavía procesa el cambio anterior: «not editable» no rompe la audiencia.
    $ok = audiencesDestination($this, Platform::TikTok, ['advertiser_id' => '700', 'ads_access_token' => 'tt']);
    ($this->in)(fn () => $sync->forceFill(['destination_id' => $ok->id, 'status' => 'active', 'platform_audience_id' => '9001'])->save());
    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();
    Http::assertSentCount(2);
    expect($sync->refresh()->status)->toBe('active')->and($sync->last_error)->toContain('todavía procesa la audiencia');
});

/** Un error de la Graph API de Meta, para los simuladores de las audiencias. */
function audiencesMetaError(int $code, ?int $sub = null, int $status = 400)
{
    return Http::response(['error' => array_filter(['message' => 'Error de Meta', 'type' => 'OAuthException', 'code' => $code, 'error_subcode' => $sub], fn ($v) => $v !== null)], $status);
}

it('Meta (0.69.9): sin los términos de audiencias personalizadas aceptados dice dónde aceptarlos en esa cuenta publicitaria', function () {
    audiencesMember($this, ['email' => 'ana@ejemplo.com']);
    $sync = audiencesSync($this, audiencesDestination($this, Platform::Meta, audiencesMeta()));
    Http::fake(['graph.facebook.com/*' => audiencesMetaError(200, 1870090)]);

    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();
    expect($sync->refresh()->status)->toBe('error')
        ->and($sync->last_error)->toContain('términos de las audiencias personalizadas')
        ->and($sync->last_error)->toContain('https://business.facebook.com/ads/manage/customaudiences/tos/?act=1234567')
        ->and($sync->last_error)->not->toContain('píxel');
});

it('Meta (0.69.9): si Meta no deja sacar personas porque la audiencia quedaría muy pequeña, las altas siguen', function () {
    audiencesMember($this, ['email' => 'ana@ejemplo.com']);
    $leo = audiencesMember($this, ['email' => 'leo@ejemplo.com']);
    $sync = audiencesSync($this, audiencesDestination($this, Platform::Meta, audiencesMeta()));
    Http::fake(function (HttpRequest $r) {
        if (str_ends_with($r->url(), '/customaudiences')) {
            return Http::response(['id' => '777']);
        }
        if (str_ends_with($r->url(), '/777/users') && $r->method() === 'DELETE') {
            return audiencesMetaError(100, ErrorTranslator::META_AUDIENCE_TOO_SMALL);
        }

        return Http::response(['num_received' => 1]);
    });
    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();
    expect($sync->refresh()->members_count)->toBe(2);

    // Leo sale del grupo y Eva entra: Meta no deja sacar a Leo, pero Eva sí entra.
    DB::table('segment_memberships')->where('contact_id', $leo->id)->delete();
    audiencesMember($this, ['email' => 'eva@ejemplo.com']);
    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();

    $posts = Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/users') && $r->method() === 'POST')->values();
    expect(Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/users') && $r->method() === 'DELETE'))->toHaveCount(1)
        ->and($posts)->toHaveCount(2)
        ->and($posts[1][0]->data()['payload']['data'])->toBe([[hash('sha256', 'eva@ejemplo.com'), '']]);
    $sync->refresh();
    expect($sync->members_count)->toBe(3)->and($sync->last_added)->toBe(1)->and($sync->last_removed)->toBe(0)
        ->and($sync->last_error)->toContain('quedaría muy pequeña')
        ->and($sync->last_synced_at)->not->toBeNull()
        ->and(AudienceMember::query()->where('audience_sync_id', $sync->id)->count())->toBe(3);
});

it('Meta (0.69.9): una audiencia borrada en Meta se crea otra vez con todo el grupo', function () {
    audiencesMember($this, ['email' => 'ana@ejemplo.com']);
    $sync = audiencesSync($this, audiencesDestination($this, Platform::Meta, audiencesMeta()));
    $created = 0;
    $deletedInMeta = false;
    Http::fake(function (HttpRequest $r) use (&$created, &$deletedInMeta) {
        if (str_ends_with($r->url(), '/act_1234567/customaudiences')) {
            $created++;

            return Http::response(['id' => (string) (899 + $created)]);
        }
        if ($deletedInMeta && str_contains($r->url(), '/900')) {
            return audiencesMetaError(100, 33);
        }
        if (str_contains($r->url(), '/act_1234567')) {
            return Http::response(['id' => 'act_1234567']);
        }

        return Http::response(['num_received' => 1]);
    });
    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();
    expect($sync->refresh()->platform_audience_id)->toBe('900')->and($sync->members_count)->toBe(1);

    // Alguien la borró en el Administrador de anuncios y llega una persona nueva.
    $deletedInMeta = true;
    audiencesMember($this, ['email' => 'eva@ejemplo.com']);
    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();

    $sync->refresh();
    $last = Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/901/users') && $r->method() === 'POST')->values();
    expect($created)->toBe(2)
        ->and($sync->platform_audience_id)->toBe('901')->and($sync->status)->toBe('active')->and($sync->last_error)->toBeNull()
        ->and($sync->members_count)->toBe(2)
        ->and($last)->toHaveCount(1)
        ->and($last[0][0]->data()['payload']['data'])->toEqualCanonicalizing([[hash('sha256', 'ana@ejemplo.com'), ''], [hash('sha256', 'eva@ejemplo.com'), '']]);
});

it('Meta (0.69.9): avisa cuántas personas del lote no pudo leer Meta sin marcar la audiencia con error', function () {
    audiencesMember($this, ['email' => 'ana@ejemplo.com']);
    audiencesMember($this, ['email' => 'leo@ejemplo.com']);
    $sync = audiencesSync($this, audiencesDestination($this, Platform::Meta, audiencesMeta()));
    Http::fake(['*customaudiences' => Http::response(['id' => '777']), '*/users' => Http::response(['num_received' => 2, 'num_invalid_entries' => 1])]);

    $this->artisan('igr:audiences:sync', ['--sync' => true])->assertSuccessful();
    expect($sync->refresh()->status)->toBe('active')->and($sync->members_count)->toBe(2)
        ->and($sync->last_error)->toContain('no pudo leer el correo o el teléfono de 1 de 2 personas');
});

it('Meta (0.69.9): borrar la audiencia en el hub la borra en Meta y, si Meta no la borra, lo dice', function () {
    $refuse = false;
    Http::fake(function (HttpRequest $r) use (&$refuse) {
        return $refuse ? audiencesMetaError(200, null, 403) : Http::response(['success' => true]);
    });
    $sync = audiencesSync($this, audiencesDestination($this, Platform::Meta, audiencesMeta()));
    ($this->in)(fn () => $sync->forceFill(['platform_audience_id' => '900', 'status' => 'active'])->save());

    $this->actingAs($this->owner)->deleteJson("{$this->api}/{$sync->publicId()}")->assertOk()
        ->assertJsonPath('deleted', true)->assertJsonPath('platform_deleted', true);
    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/900') && $r->header('Authorization') === ['Bearer EAAB-token']);

    // Meta no la borra (sin permiso): la del hub se borra igual y la respuesta dice qué pasó.
    $refuse = true;
    $other = audiencesSync($this, audiencesDestination($this, Platform::Meta, audiencesMeta()));
    ($this->in)(fn () => $other->forceFill(['platform_audience_id' => '901', 'status' => 'active'])->save());
    $res = $this->actingAs($this->owner)->deleteJson("{$this->api}/{$other->publicId()}")->assertOk()
        ->assertJsonPath('deleted', true)->assertJsonPath('platform_deleted', false);
    expect($res->json('message'))->toContain('cuenta publicitaria')
        ->and(($this->in)(fn () => AudienceSync::query()->count()))->toBe(0);
});
