<?php

use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Measurement\Audiences\Models\AudienceMember;
use App\Domain\Measurement\Audiences\Models\AudienceSync;
use App\Domain\Measurement\Enums\DestinationMode;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Privacy\Jobs\EraseSiteLocalData;
use App\Domain\Privacy\Models\DataRequest;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
            ->and(DB::table('suppressions')->where('workspace_id', $this->ws->id)->count())->toBe(3);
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
