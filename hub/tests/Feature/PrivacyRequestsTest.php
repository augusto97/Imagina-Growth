<?php

use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactField;
use App\Domain\Measurement\Audiences\Models\AudienceMember;
use App\Domain\Measurement\Audiences\Models\AudienceSync;
use App\Domain\Measurement\Enums\DestinationMode;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Models\Notice;
use App\Domain\Privacy\Jobs\EraseSiteLocalData;
use App\Domain\Privacy\Models\DataRequest;
use App\Domain\Privacy\Support\ContactDataPdf;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site, $this->secret] = $this->connectedSite($this->ws);
    $order = $this->orderSnapshot(['consents' => ['whatsapp_marketing' => true, 'text_version' => 'v1']]);
    $this->postSigned($this->site, $this->secret, [
        $this->envelope($this->site, 'order.paid', ['order' => $order], ['identity' => ['anonymous_id' => 'anon-ana']]),
    ]);
    $this->runWorker();
    $this->contact = app(CurrentWorkspace::class)->run($this->ws, fn () => Contact::query()->firstOrFail());
    $this->api = "/api/w/{$this->ws->publicId()}";
});

it('exporta todos los datos de la persona con auditoría', function () {
    $req = $this->actingAs($this->owner)->postJson("{$this->api}/contacts/{$this->contact->publicId()}/data-requests", ['kind' => 'access'])->assertCreated();
    expect($req->json('due_at'))->not->toBeNull();
    $this->actingAs($this->owner)->postJson("{$this->api}/data-requests/{$req->json('id')}/execute")->assertOk()->assertJsonPath('status', 'completed');

    $download = $this->actingAs($this->owner)->get("{$this->api}/data-requests/{$req->json('id')}/download")->assertOk();
    $data = json_decode($download->getContent(), true);
    expect($data['profile']['email'])->toBe('ana@ejemplo.com')
        ->and($data['orders'])->toHaveCount(1)
        ->and(collect($data['consents'])->pluck('channel')->sort()->values()->all())->toBe(['email', 'whatsapp'])
        ->and($data['consent_evidence'])->toHaveCount(2)
        ->and(count($data['events']))->toBeGreaterThanOrEqual(1);
    expect(DB::table('audit_logs')->where('action', 'contact.exported')->exists())->toBeTrue();
});

it('borra de punta a punta: MariaDB, ClickHouse y caché, conservando pedidos y la evidencia mínima', function () {
    $req = $this->actingAs($this->owner)->postJson("{$this->api}/contacts/{$this->contact->publicId()}/data-requests", ['kind' => 'delete'])->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->api}/data-requests/{$req->json('id')}/execute")->assertUnprocessable();
    $this->actingAs($this->owner)->postJson("{$this->api}/data-requests/{$req->json('id')}/execute", ['confirm' => 'BORRAR'])->assertOk()
        ->assertJsonPath('result.deleted.contacts', 1);

    app(CurrentWorkspace::class)->run($this->ws, function () {
        expect(Contact::query()->withTrashed()->count())->toBe(0)
            ->and(Order::query()->count())->toBe(1)
            ->and(Order::query()->value('contact_id'))->toBeNull()
            ->and(DB::table('contact_identities')->count())->toBe(0)
            ->and(DB::table('contact_consents')->count())->toBe(0)
            ->and(DB::table('suppressions')->where('workspace_id', $this->ws->id)->pluck('reason')->all())->toBe(['erased', 'erased', 'erased']);
    });
    $left = $this->chRows($this->ws, "SELECT count() AS c FROM events WHERE workspace_id = {workspace_id:UInt32} AND (contact_id != '' OR anonymous_id = 'anon-ana')");
    expect((int) $left[0]['c'])->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'contact.deleted')->exists())->toBeTrue();
});

it('la supresión llega a mensajes, fidelización, referidos, reseñas, avisos, capturas y audiencias', function () {
    $cid = $this->contact->id;
    $ws = $this->ws->id;
    $now = now();
    $destination = app(CurrentWorkspace::class)->run($this->ws, fn () => AdDestination::query()->create([
        'workspace_id' => $ws, 'platform' => Platform::Meta, 'name' => 'Meta',
        'config' => ['ad_account_id' => '1234567', 'ads_access_token' => 'EAAB-token'], 'mode' => DestinationMode::ServerOnly, 'status' => 'active',
    ]));
    $sync = app(CurrentWorkspace::class)->run($this->ws, fn () => AudienceSync::query()->create([
        'workspace_id' => $ws, 'segment_id' => '01JD3QG7Y2V8K6N4M5P9R0S1T2', 'destination_id' => $destination->id, 'name' => 'Clientes', 'platform_audience_id' => '777', 'status' => 'active', 'members_count' => 1,
    ]));
    AudienceMember::query()->create(['audience_sync_id' => $sync->id, 'contact_id' => $cid, 'identifiers' => ['email' => hash('sha256', 'ana@ejemplo.com')], 'synced_at' => $now]);
    Http::fake(['graph.facebook.com/*' => Http::response(['num_received' => 1])]);

    DB::table('messages')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws, 'contact_id' => $cid, 'channel' => 'email', 'direction' => 'out', 'kind' => 'marketing', 'source_type' => 'manual', 'status' => 'sent', 'idempotency_key' => 'k1', 'created_at' => $now, 'updated_at' => $now]);
    DB::table('loyalty_ledger')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws, 'contact_id' => $cid, 'kind' => 'points', 'delta' => 100, 'balance_after' => 100, 'currency' => null, 'status' => 'confirmed', 'reason' => 'order', 'idempotency_key' => 'order:1', 'created_at' => $now]);
    DB::table('reviews')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws, 'site_id' => $this->site->id, 'contact_id' => $cid, 'rating' => 5, 'body' => 'Muy buena', 'author_name' => 'Ana R.', 'status' => 'published', 'source' => 'hub', 'created_at' => $now, 'updated_at' => $now]);
    DB::table('product_watches')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws, 'site_id' => $this->site->id, 'contact_id' => $cid, 'external_product_id' => '88', 'kind' => 'back_in_stock', 'channel' => 'email', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);

    $req = $this->actingAs($this->owner)->postJson("{$this->api}/contacts/{$this->contact->publicId()}/data-requests", ['kind' => 'access'])->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->api}/data-requests/{$req->json('id')}/execute")->assertOk();
    $data = json_decode($this->actingAs($this->owner)->get("{$this->api}/data-requests/{$req->json('id')}/download")->getContent(), true);
    expect($data['messages'])->toHaveCount(1)->and($data['loyalty']['ledger'])->toHaveCount(1)
        ->and($data['reviews'][0]['body'])->toBe('Muy buena')->and($data['product_alerts'])->toHaveCount(1);

    $del = $this->actingAs($this->owner)->postJson("{$this->api}/contacts/{$this->contact->publicId()}/data-requests", ['kind' => 'delete'])->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->api}/data-requests/{$del->json('id')}/execute", ['confirm' => 'BORRAR'])->assertOk()
        ->assertJsonPath('result.deleted.audiences', 1);

    expect(DB::table('messages')->where('contact_id', $cid)->count())->toBe(0)
        ->and(DB::table('loyalty_ledger')->where('contact_id', $cid)->count())->toBe(0)
        ->and(DB::table('product_watches')->where('contact_id', $cid)->count())->toBe(0)
        ->and(DB::table('reviews')->count())->toBe(1)
        ->and(DB::table('reviews')->value('contact_id'))->toBeNull()
        ->and(DB::table('reviews')->value('author_name'))->toBeNull()
        ->and(DB::table('audience_members')->count())->toBe(0);
    $removed = Http::recorded(fn ($r) => str_ends_with($r->url(), '/users') && $r->method() === 'DELETE');
    expect($removed)->toHaveCount(1);
});

it('solo owner y admin borran; marketing no exporta', function () {
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);
    $this->actingAs($marketing)->postJson("{$this->api}/contacts/{$this->contact->publicId()}/data-requests", ['kind' => 'access'])->assertForbidden();
    $this->actingAs($marketing)->postJson("{$this->api}/contacts/{$this->contact->publicId()}/data-requests", ['kind' => 'delete'])->assertForbidden();
});

it('WordPress crea solicitudes sin revelar si la persona existe y con plazo en días hábiles', function () {
    $known = $this->signedJson('POST', '/v1/s/privacy/requests', $this->site, $this->secret, ['kind' => 'delete', 'email' => 'ANA@ejemplo.com', 'wp_request_id' => 7])->assertStatus(202);
    $unknown = $this->signedJson('POST', '/v1/s/privacy/requests', $this->site, $this->secret, ['kind' => 'access', 'email' => 'nadie@ejemplo.com'])->assertStatus(202);
    expect(array_keys($known->json()))->toBe(array_keys($unknown->json()));

    app(CurrentWorkspace::class)->run($this->ws, function () {
        $rows = DataRequest::query()->orderBy('kind')->get();
        expect($rows->pluck('contact_id')->filter()->values()->all())->toBe([$this->contact->id])
            ->and($rows[0]->requester)->toBe('nadie@ejemplo.com')
            ->and($rows[0]->getRawOriginal('requester'))->not->toContain('nadie@')
            ->and($rows[0]->due_at->isWeekend())->toBeFalse();
    });
});

it('Fase 5: exporta y borra leads con su historia, citas, cotizaciones y las entregas de webhooks de sus eventos', function () {
    $cid = $this->contact->id;
    $ws = $this->ws->id;
    $now = now();
    $lead = (string) Str::ulid();
    DB::table('leads')->insert(['id' => $lead, 'workspace_id' => $ws, 'contact_id' => $cid, 'stage' => 'won', 'service' => 'Ortodoncia', 'value_ws' => '2500000.00', 'origin' => 'form',
        'source' => json_encode(['channel' => 'paid_search', 'utm_campaign' => 'sonrisa', 'gclid' => 'Cj0-secreto']), 'score' => 70, 'temperature' => 'hot', 'won_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
    DB::table('lead_activities')->insert([
        ['workspace_id' => $ws, 'lead_id' => $lead, 'kind' => 'created', 'actor' => 'system', 'data' => null, 'created_at' => $now],
        ['workspace_id' => $ws, 'lead_id' => $lead, 'kind' => 'note', 'actor' => 'usuario', 'data' => json_encode(['body' => 'cifrada']), 'created_at' => $now],
    ]);
    $service = (string) Str::ulid();
    DB::table('booking_services')->insert(['id' => $service, 'workspace_id' => $ws, 'name' => 'Valoración', 'slug' => 'valoracion', 'created_at' => $now, 'updated_at' => $now]);
    DB::table('appointments')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws, 'contact_id' => $cid, 'service_id' => $service, 'lead_id' => $lead,
        'starts_at' => $now->copy()->addDays(2), 'ends_at' => $now->copy()->addDays(2)->addMinutes(30), 'status' => 'booked', 'channel' => 'page', 'manage_token' => 'tok', 'created_at' => $now, 'updated_at' => $now]);
    $calc = (string) Str::ulid();
    DB::table('quote_calculators')->insert(['id' => $calc, 'workspace_id' => $ws, 'name' => 'Diseño de sonrisa', 'definition' => '{}', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    foreach ([[$cid, null], [null, 'anon-ana']] as [$contactId, $anon]) {
        DB::table('quotes')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws, 'calculator_id' => $calc, 'contact_id' => $contactId, 'anonymous_id' => $anon,
            'answers' => json_encode(['dientes' => 8]), 'estimate_min' => '1800000.00', 'estimate_max' => '2400000.00', 'currency' => 'COP', 'created_at' => $now, 'updated_at' => $now]);
    }
    // Webhooks: la entrega de su order.paid y la de contact.created se borran; la de otra persona queda.
    $sub = (string) Str::ulid();
    DB::table('webhook_subscriptions')->insert(['id' => $sub, 'workspace_id' => $ws, 'url' => 'https://crm.example.co/hook', 'events' => '["order.paid"]', 'secret' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    $paid = $this->chRows($this->ws, "SELECT toString(event_id) AS id FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'order.paid'")[0]['id'];
    $created = Uuid::uuid5(Uuid::NAMESPACE_URL, 'igr:contact.created:'.$cid)->toString();
    foreach ([$paid, $created, '0193a7b2-6c1e-7f3a-9a51-2f6d1c0e4b70'] as $eventId) {
        DB::table('webhook_deliveries')->insert(['workspace_id' => $ws, 'subscription_id' => $sub, 'event' => 'order.paid', 'event_id' => $eventId, 'payload' => 'cifrado', 'attempt' => 1, 'created_at' => $now]);
    }

    $req = $this->actingAs($this->owner)->postJson("{$this->api}/contacts/{$this->contact->publicId()}/data-requests", ['kind' => 'access'])->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->api}/data-requests/{$req->json('id')}/execute")->assertOk();
    $data = json_decode($this->actingAs($this->owner)->get("{$this->api}/data-requests/{$req->json('id')}/download")->getContent(), true);
    expect($data['leads'])->toHaveCount(1)
        ->and($data['leads'][0])->toMatchArray(['stage' => 'won', 'service' => 'Ortodoncia', 'value' => '2500000.00', 'origin' => 'form'])
        ->and($data['leads'][0]['source'])->toBe(['channel' => 'paid_search', 'utm_campaign' => 'sonrisa'])
        ->and(collect($data['leads'][0]['history'])->firstWhere('kind', 'note')['detail'])->toBe('(nota interna del negocio)')
        ->and($data['appointments'])->toHaveCount(1)->and($data['appointments'][0]['service'])->toBe('Valoración')
        ->and($data['quotes'])->toHaveCount(2)->and($data['quotes'][0]['calculator'])->toBe('Diseño de sonrisa')->and($data['quotes'][0]['answers'])->toBe(['dientes' => 8]);

    $del = $this->actingAs($this->owner)->postJson("{$this->api}/contacts/{$this->contact->publicId()}/data-requests", ['kind' => 'delete'])->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->api}/data-requests/{$del->json('id')}/execute", ['confirm' => 'BORRAR'])->assertOk()
        ->assertJsonPath('result.deleted.leads', 1)->assertJsonPath('result.deleted.appointments', 1)
        ->assertJsonPath('result.deleted.quotes', 2)->assertJsonPath('result.deleted.webhook_deliveries', 2);
    expect(DB::table('leads')->count())->toBe(0)->and(DB::table('lead_activities')->count())->toBe(0)
        ->and(DB::table('appointments')->count())->toBe(0)->and(DB::table('quotes')->count())->toBe(0)
        ->and(DB::table('webhook_deliveries')->pluck('event_id')->all())->toBe(['0193a7b2-6c1e-7f3a-9a51-2f6d1c0e4b70'])
        ->and(DB::table('booking_services')->count())->toBe(1);
});

it('0.45.0: pide a los sitios con el plugin 0.1.15 borrar lo que guardan de la persona, cifrado y sin repetir datos en el log', function () {
    $commands = [];
    Http::fake(['tienda.co/wp-json/*' => function (Request $r) use (&$commands) {
        $commands[] = json_decode($r->body(), true);

        return Http::response(['ok' => true, 'data' => ['outbox_removed' => 1, 'customers_cleared' => 1]]);
    }]);
    [$old] = $this->connectedSite($this->ws, 'vieja.co');
    app(CurrentWorkspace::class)->run($this->ws, function () use ($old) {
        $this->site->forceFill(['plugin_version' => '0.1.15'])->save();
        $old->forceFill(['plugin_version' => '0.1.14'])->save();
    });
    $ref = app(CurrentWorkspace::class)->run($this->ws, fn () => DB::table('contact_identities')->where('contact_id', $this->contact->id)->where('type', 'customer_ref')->value('value'));

    $req = $this->actingAs($this->owner)->postJson("{$this->api}/contacts/{$this->contact->publicId()}/data-requests", ['kind' => 'delete'])->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->api}/data-requests/{$req->json('id')}/execute", ['confirm' => 'BORRAR'])->assertOk()
        ->assertJsonPath('result.deleted.sites_erase_queued', 1);

    expect($commands)->toHaveCount(1)
        ->and($commands[0]['command'])->toBe('privacy.erase_local')
        ->and($commands[0]['args']['emails'])->toBe(['ana@ejemplo.com'])
        ->and($commands[0]['args']['phones'])->toBe(['+573001234567'])
        ->and($ref)->toEndWith(':wc:77')
        ->and($commands[0]['args']['customer_refs'])->toBe(['wc:77']);
    // El job va cifrado: el correo no queda legible en la cola.
    expect((new ReflectionClass(EraseSiteLocalData::class))->implementsInterface(ShouldBeEncrypted::class))->toBeTrue();
});

it('0.80.0: al borrar a una persona, sus citas se quitan del calendario de quien atiende, también las pasadas', function () {
    config(['igr-bookings.google.client_id' => 'cid', 'igr-bookings.google.client_secret' => 'secret']);
    $ws = $this->ws->id;
    $staff = app(CurrentWorkspace::class)->run($this->ws, fn () => BookingStaff::query()->create(['workspace_id' => $ws, 'name' => 'Laura', 'timezone' => 'America/Bogota', 'active' => true,
        'calendar' => ['access_token' => 'tok', 'refresh_token' => 'ref', 'expires_at' => now()->getTimestamp() + 3600, 'calendar_id' => 'primary']]));
    $service = (string) Str::ulid();
    DB::table('booking_services')->insert(['id' => $service, 'workspace_id' => $ws, 'name' => 'Valoración', 'slug' => 'valoracion', 'created_at' => now(), 'updated_at' => now()]);
    foreach ([['evtfuturo', 2, 'booked'], ['evtcancelada', 3, 'cancelled'], ['evtpasada', -5, 'completed']] as [$event, $days, $status]) {
        DB::table('appointments')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws, 'contact_id' => $this->contact->id, 'service_id' => $service, 'staff_id' => $staff->id,
            'starts_at' => now()->addDays($days), 'ends_at' => now()->addDays($days)->addMinutes(30), 'status' => $status, 'channel' => 'page', 'manage_token' => 'tok-'.$event,
            'external_calendar_event_id' => $event, 'created_at' => now(), 'updated_at' => now()]);
    }
    Http::fake(['www.googleapis.com/*' => Http::response('', 204)]);

    $del = $this->actingAs($this->owner)->postJson("{$this->api}/contacts/{$this->contact->publicId()}/data-requests", ['kind' => 'delete'])->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->api}/data-requests/{$del->json('id')}/execute", ['confirm' => 'BORRAR'])->assertOk()
        ->assertJsonPath('result.deleted.appointments', 3)->assertJsonPath('result.deleted.calendar_events', 3);
    $deleted = Http::recorded(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), 'googleapis.com'))->map(fn ($pair) => basename((string) parse_url($pair[0]->url(), PHP_URL_PATH)))->values()->all();
    expect($deleted)->toEqualCanonicalizing(['evtfuturo', 'evtcancelada', 'evtpasada']);
});

it('0.78.0: la migración pasa a «borró sus datos» solo los bloqueos que dejó un borrado', function () {
    $ws = $this->ws->id;
    $block = fn (string $channel, string $value, $at) => DB::table('suppressions')->insert(['workspace_id' => $ws, 'channel' => $channel, 'value_bidx' => str_pad($value, 64, '0'), 'reason' => 'manual', 'created_at' => $at]);
    $log = fn (string $action, array $changes, $at) => DB::table('audit_logs')->insert(['workspace_id' => $ws, 'action' => $action, 'changes' => json_encode($changes), 'created_at' => $at]);
    $day = now()->subDays(20)->startOfSecond();
    foreach (['email', 'whatsapp', 'sms'] as $channel) {
        $block($channel, 'a', $day);
    }
    $log('contact.deleted', [], $day->copy()->addSeconds(4));
    $block('email', 'b', $day->copy()->subDays(3));             // a mano, otro día
    $log('suppression.added', ['channel' => 'email', 'value' => 'b**'], $day->copy()->subDays(3));
    $block('whatsapp', 'c', $day->copy()->addSecond());         // a mano, mientras se borraba otra persona
    $log('suppression.added', ['channel' => 'whatsapp', 'value' => '+57***'], $day->copy()->addSecond());

    $migration = require database_path('migrations/2027_09_28_780302_mark_erased_suppressions.php');
    $migration->up();
    $erased = DB::table('suppressions')->where('reason', 'erased')->get()->map(fn ($r) => $r->channel.$r->value_bidx[0])->all();
    expect($erased)->toEqualCanonicalizing(['emaila', 'smsa'])->and(DB::table('suppressions')->where('reason', 'manual')->count())->toBe(3);
    $migration->down();
    expect(DB::table('suppressions')->where('reason', 'manual')->count())->toBe(5);
});

it('0.78.0: la copia trae el texto de los mensajes y se descarga también en un PDF que la persona puede leer', function () {
    app(CurrentWorkspace::class)->run($this->ws, function () {
        $message = fn (string $direction, array $payload, int $minute) => Message::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
            'direction' => $direction, 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'sent', 'payload' => $payload, 'queued_at' => now()])->forceFill(['created_at' => now()->subHour()->addMinutes($minute)])->save();
        $message('in', ['type' => 'text', 'text' => '¿Tienen la talla M?'], 1);
        $message('out', ['wa' => ['name' => 'pedido_listo', 'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Ana']]]]]], 2);
        $message('in', ['type' => 'image'], 3);
        $this->contact->forceFill(['birthday' => '1990-05-02', 'custom_attributes' => ['talla' => 'M']])->save();
        ContactField::query()->create(['workspace_id' => $this->ws->id, 'key' => 'talla', 'label' => 'Talla', 'type' => 'text']);
    });
    $req = $this->actingAs($this->owner)->postJson("{$this->api}/contacts/{$this->contact->publicId()}/data-requests", ['kind' => 'access'])->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->api}/data-requests/{$req->json('id')}/execute")->assertOk();
    $url = "{$this->api}/data-requests/{$req->json('id')}/download";
    $data = json_decode($this->actingAs($this->owner)->get($url)->assertOk()->getContent(), true);
    expect(array_column($data['messages'], 'text'))->toBe(['¿Tienen la talla M?', '[Plantilla: pedido listo] Ana', '[Foto]']);

    $pdf = $this->actingAs($this->owner)->get($url.'?formato=pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect(substr((string) $pdf->getContent(), 0, 5))->toBe('%PDF-');
    $view = app(CurrentWorkspace::class)->run($this->ws, fn () => ContactDataPdf::view($this->ws, $data));
    $html = view('privacy.contact-data-pdf', $view)->render();
    expect(collect($view['facts'])->pluck(1, 0)->all())->toMatchArray(['Correo' => 'ana@ejemplo.com', 'Talla' => 'M', 'Cumpleaños' => '2 may. 1990'])
        ->and(array_column($view['sections'], 'title'))->toContain('Permisos para escribirte', 'Pedidos')
        ->and($view['messages'][0])->toMatchArray(['who' => 'Tú · WhatsApp', 'text' => '¿Tienen la talla M?'])
        ->and($html)->toContain('Aceptaste')->not->toContain('granted')->not->toContain('(índice cifrado)');

    // Al borrar a la persona, la copia que se le entregó tampoco se queda guardada.
    $file = app(CurrentWorkspace::class)->run($this->ws, fn () => DataRequest::findByPublicId($req->json('id'))->evidence['export']);
    expect(Storage::disk('local')->exists($file))->toBeTrue();
    $del = $this->actingAs($this->owner)->postJson("{$this->api}/contacts/{$this->contact->publicId()}/data-requests", ['kind' => 'delete'])->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->api}/data-requests/{$del->json('id')}/execute", ['confirm' => 'BORRAR'])->assertOk();
    expect(Storage::disk('local')->exists($file))->toBeFalse();
    $this->actingAs($this->owner)->get($url)->assertNotFound();
});

it('0.84.0: pedir los datos enseguida vuelve con lo que escribió y un aviso, y al enviarlo otra vez entra', function () {
    $url = '/legal/datos/'.$this->ws->publicId();
    $stamp = function (string $html): string {
        preg_match('/name="t" value="([^"]+)"/', $html, $m);

        return $m[1] ?? '';
    };
    $back = $this->post($url, ['kind' => 'delete', 'who' => 'ana@ejemplo.com', 't' => $stamp((string) $this->get($url)->getContent())])->assertStatus(422)
        ->assertSee('Tus datos llegaron demasiado rápido')->assertSee('value="ana@ejemplo.com"', false);
    $this->actingAs($this->owner)->getJson("{$this->api}/data-requests")->assertOk()->assertJsonCount(0, 'data');

    $this->travel(3)->seconds();
    $this->post($url, ['kind' => 'delete', 'who' => 'ana@ejemplo.com', 't' => $stamp((string) $back->getContent())])->assertOk()->assertSee('Recibimos tu solicitud');
    $this->getJson("{$this->api}/data-requests")->assertOk()->assertJsonCount(1, 'data');
});

it('0.78.0: el formulario público deja la solicitud sin decir si la persona existe, avisa al dueño y no la repite', function () {
    $url = '/legal/datos/'.$this->ws->publicId();
    $stamp = function () use ($url): string {
        $html = $this->get($url)->assertOk()->assertSee('Que borren mis datos')->getContent();
        preg_match('/name="t" value="([^"]+)"/', (string) $html, $m);
        $this->travel(20)->seconds();

        return $m[1];
    };
    $known = $this->post($url, ['kind' => 'delete', 'who' => '300 123 4567', 't' => $stamp()])->assertOk()->assertSee('Recibimos tu solicitud');
    $unknown = $this->post($url, ['kind' => 'delete', 'who' => 'nadie@ejemplo.com', 't' => $stamp()])->assertOk();
    expect($known->getContent())->toBe($unknown->getContent());
    $this->post($url, ['kind' => 'delete', 'who' => '+57 300 1234567', 't' => $stamp()])->assertOk(); // la misma, repetida
    $this->post($url, ['kind' => 'access', 'who' => 'no es un correo', 't' => $stamp()])->assertStatus(422)->assertSee('Escribe el correo completo');
    $this->post($url, ['kind' => 'access', 'who' => 'robot@ejemplo.com', 'website' => 'x', 't' => $stamp()])->assertOk();
    $this->post($url, ['kind' => 'access', 'who' => 'robot@ejemplo.com'])->assertStatus(422);
    $this->get('/legal/datos/ws_01JDZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();

    $list = $this->actingAs($this->owner)->getJson("{$this->api}/data-requests")->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('form_url', url($url));
    $rows = collect($list->json('data'))->keyBy('requester');
    expect($rows['+573001234567']['contact_id'])->toBe($this->contact->publicId())->and($rows['nadie@ejemplo.com']['contact_id'])->toBeNull()
        ->and($rows['nadie@ejemplo.com']['origin'])->toBe('public_form');
    // Ya borrada, de quien la pidió queda solo la constancia, tapada.
    $done = $this->actingAs($this->owner)->postJson("{$this->api}/data-requests/{$rows['+573001234567']['id']}/execute", ['confirm' => 'BORRAR'])->assertOk()->json('requester');
    expect($done)->not->toBeNull()->not->toContain('3001234567');
    $notices = app(CurrentWorkspace::class)->run($this->ws, fn () => Notice::query()->where('kind', 'data_request.received')->where('user_id', $this->owner->id)->get());
    expect($notices)->toHaveCount(2)->and($notices[0]->body)->toContain('Alguien pidió que borres sus datos')
        ->and($notices->toJson())->not->toContain('300123')->not->toContain('nadie@');
    expect((string) DB::table('audit_logs')->where('action', 'data_request.created')->get()->toJson())->not->toContain('nadie@')->not->toContain('3001234567');
});

it('0.78.0: avisa una sola vez cuando quedan tres días de plazo', function () {
    $this->signedJson('POST', '/v1/s/privacy/requests', $this->site, $this->secret, ['kind' => 'access', 'email' => 'nadie@ejemplo.com'])->assertStatus(202);
    $due = DB::table('notices')->where('kind', 'data_request.due');
    $this->artisan('igr:privacy:remind')->assertSuccessful();
    expect($due->count())->toBe(0);
    DB::table('data_requests')->update(['due_at' => now()->addDays(2)]);
    $this->artisan('igr:privacy:remind')->assertSuccessful();
    $this->travel(25)->hours();
    $this->artisan('igr:privacy:remind')->assertSuccessful();
    expect($due->where('user_id', $this->owner->id)->count())->toBe(1);
});

it('0.78.0: una solicitud que llegó antes que la persona se atiende con lo que hay de ella', function () {
    $this->signedJson('POST', '/v1/s/privacy/requests', $this->site, $this->secret, ['kind' => 'access', 'email' => 'nueva@ejemplo.com'])->assertStatus(202);
    app(CurrentWorkspace::class)->run($this->ws, fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Nueva', 'email' => 'nueva@ejemplo.com', 'email_bidx' => BlindIndex::email($this->ws->id, 'nueva@ejemplo.com')]));
    $id = $this->actingAs($this->owner)->getJson("{$this->api}/data-requests")->json('data.0.id');
    $this->actingAs($this->owner)->postJson("{$this->api}/data-requests/{$id}/execute")->assertOk()->assertJsonPath('downloadable', true);
});
