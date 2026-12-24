<?php

use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Models\Contact;
use App\Domain\ImaginaBase\Actions\PushToBase;
use App\Domain\ImaginaBase\Jobs\ApplyBaseChangeJob;
use App\Domain\ImaginaBase\Models\BaseConnection;
use App\Domain\ImaginaBase\Models\BaseRecord;
use App\Domain\ImaginaBase\Models\BaseSync;
use App\Domain\ImaginaBase\Support\BaseApiException;
use App\Domain\ImaginaBase\Support\BaseClient;
use App\Domain\ImaginaBase\Support\BaseSignature;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Services\Contracts\LeadIntake;
use App\Domain\Services\Data\LeadIntakeInput;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\ImaginaBase\Support\FakeBase;

/*
 * Imagina Base (0.64.0, modulos.md M19): conectar con la llave, llevar clientes, leads y pedidos a una lista (sin
 * duplicar los que ya estaban), mandar solo lo que cambió y traer de vuelta lo que se cambia en Base, sin ecos.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-07-12 10:00:00', 'America/Bogota'));
    $this->base = FakeBase::install();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Tienda La 14');
    $this->api = "/api/w/{$this->ws->publicId()}/integrations/imagina-base";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
});

function ibContact($test, string $first, ?string $email, ?string $phone = null, array $more = []): Contact
{
    return ($test->in)(fn () => Contact::query()->create($more + [
        'workspace_id' => $test->ws->id, 'first_name' => $first, 'last_name' => 'Ruiz', 'country' => 'CO',
        'email' => $email, 'email_bidx' => $email !== null ? BlindIndex::email($test->ws->id, $email) : null,
        'phone' => $phone, 'phone_bidx' => $phone !== null ? BlindIndex::phone($test->ws->id, $phone) : null,
    ]));
}

function ibConnect($test): void
{
    $test->actingAs($test->owner)->postJson("{$test->api}/connection", ['token' => FakeBase::TOKEN])->assertCreated();
}

/** Clientes a una lista nueva con los campos creados en Base. */
function ibContactsSync($test, array $extra = []): BaseSync
{
    ibSettle($test);
    $test->actingAs($test->owner)->putJson("{$test->api}/syncs/contacts", $extra + [
        'list' => ['create' => ['name' => 'Clientes de Growth']],
        'fields' => [
            ['growth' => 'growth_id', 'create' => true],
            ['growth' => 'name', 'create' => true, 'direction' => 'both'],
            ['growth' => 'email', 'create' => true],
            ['growth' => 'phone', 'create' => true],
            ['growth' => 'city', 'create' => true, 'direction' => 'both'],
            ['growth' => 'lifecycle', 'create' => true],
        ],
    ])->assertOk();

    return ($test->in)(fn () => BaseSync::query()->where('source', 'contacts')->firstOrFail());
}

/** El envío deja asentar unos segundos lo recién cambiado (`PushToBase::SETTLE_SECONDS`). */
function ibSettle($test): void
{
    $test->travel(PushToBase::SETTLE_SECONDS + 5)->seconds();
}

function ibSecret($test): string
{
    return (string) ($test->in)(fn () => BaseConnection::query()->firstOrFail()->webhookSecret());
}

function ibDeliver($test, array $delivery, ?string $webhookId = null)
{
    [$raw, $signature] = $delivery;
    $id = ($test->in)(fn () => BaseConnection::query()->firstOrFail()->publicId());
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_SIGNATURE' => $signature];
    if ($webhookId !== null) {
        $server['HTTP_X_WEBHOOK_ID'] = $webhookId;
    }

    return $test->call('POST', "/webhooks/imagina-base/{$id}", [], [], [], $server, $raw);
}

function ibLink($test, string $syncId, string $sourceId): ?BaseRecord
{
    return ($test->in)(fn () => BaseRecord::query()->where('sync_id', $syncId)->where('source_id', $sourceId)->first());
}

it('conecta con la llave, la guarda cifrada y nunca la devuelve', function () {
    $this->actingAs($this->owner)->postJson("{$this->api}/connection", ['token' => 'una-llave-cualquiera'])->assertUnprocessable()->assertJsonValidationErrors('token');

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/connection", ['token' => FakeBase::TOKEN])->assertCreated();
    expect($res->json('connection.tenant_name'))->toBe('Empresa Demo')
        ->and($res->json('connection.connected_as'))->toBe('Laura Gómez')
        ->and($res->json('connection.token_hint'))->toBe('CDEF')
        ->and($res->getContent())->not->toContain('ib_pat_');
    expect((string) DB::table('base_connections')->value('config'))->not->toContain('ib_pat_');

    $show = $this->actingAs($this->owner)->getJson($this->api)->assertOk();
    expect($show->getContent())->not->toContain('ib_pat_')
        ->and($show->json('sources.*.source'))->toBe(['contacts', 'leads', 'orders'])
        ->and(collect($show->json('catalog.contacts'))->pluck('key'))->toContain('growth_id', 'email', 'phone', 'city');
});

it('rechaza una llave de solo lectura o que Base no reconoce', function () {
    $this->base->scope = 'read';
    $this->actingAs($this->owner)->postJson("{$this->api}/connection", ['token' => FakeBase::TOKEN])->assertUnprocessable()->assertJsonValidationErrors('token');
    $this->base->scope = 'full';
    $this->actingAs($this->owner)->postJson("{$this->api}/connection", ['token' => 'ib_pat_otraLlaveQueNoExiste123456'])->assertUnprocessable()
        ->assertJsonPath('errors.token.0', fn ($m) => str_contains($m, 'no reconoce'));
    expect(DB::table('base_connections')->count())->toBe(0);
});

it('solo el dueño o un administrador ve y cambia la conexión', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->getJson($this->api)->assertForbidden();
    $this->actingAs($agent)->postJson("{$this->api}/connection", ['token' => FakeBase::TOKEN])->assertForbidden();
});

it('crea la lista y los campos en Base y lleva a los clientes que tienen correo o WhatsApp', function () {
    $ana = ibContact($this, 'Ana', 'ana@correo.co', '+573001112233', ['city' => 'Manizales']);
    ibContact($this, 'Luis', null, '+573004445566');
    ibContact($this, 'Sin datos', null);
    ibConnect($this);
    $sync = ibContactsSync($this);

    $listId = $sync->list_id;
    expect($this->base->lists[$listId]['name'])->toBe('Clientes de Growth')
        ->and($sync->list_slug)->toBe($this->base->lists[$listId]['slug']);
    $fields = collect($this->base->fields[$listId])->keyBy('label');
    expect($fields->pluck('type', 'label')->all())->toMatchArray(['Correo' => 'email', 'WhatsApp' => 'phone', 'Ciudad' => 'text'])
        ->and(collect($this->base->fields[$listId])->firstWhere('slug', 'id_en_imagina_growth')['is_unique'] ?? null)->toBeTrue();
    // La lista de «tipo de cliente» nace con sus opciones.
    $lifecycle = collect($this->base->fields[$listId])->firstWhere('type', 'select');
    expect(count($lifecycle['config']['options']))->toBeGreaterThan(1);

    // Llegaron los dos con correo o WhatsApp, no el que no tiene ninguno.
    expect($this->base->records[$listId])->toHaveCount(2);
    $record = collect($this->base->records[$listId])->first(fn ($r) => in_array('ana@correo.co', $r['data'], true));
    $cells = $this->base->cells($listId, $record['id']);
    expect($cells)->toMatchArray(['id_en_imagina_growth' => 'ct_'.$ana->id, 'correo' => 'ana@correo.co', 'whatsapp' => '+573001112233', 'ciudad' => 'Manizales'])
        ->and($cells['nombre'])->toBe('Ana Ruiz');
    expect(ibLink($this, $sync->id, $ana->id)?->record_id)->toBe($record['id']);

    $show = $this->actingAs($this->owner)->getJson($this->api)->assertOk()->json('sources.0.sync');
    expect($show['counts'])->toMatchArray(['total' => 2, 'linked' => 2, 'failed' => 0])
        ->and($show['list']['url'])->toBe(FakeBase::URL.'/lists/'.$sync->list_slug.'/records')
        ->and($show['status'])->toBe('ok');
});

it('enlaza los registros que ya estaban en Base por el correo, sin duplicar ni borrar lo que tenían', function () {
    $listId = $this->base->addList('Clientes', [
        ['label' => 'Nombre', 'type' => 'text', 'slug' => 'nombre'],
        ['label' => 'Correo', 'type' => 'email', 'slug' => 'correo'],
        ['label' => 'Ciudad', 'type' => 'text', 'slug' => 'ciudad'],
        ['label' => 'ID en Growth', 'type' => 'text', 'slug' => 'id_en_growth'],
    ]);
    $existing = $this->base->addRecord($listId, ['nombre' => 'Ana R.', 'correo' => 'ANA@correo.co', 'ciudad' => 'Pereira']);
    $ana = ibContact($this, 'Ana', 'ana@correo.co');
    ibConnect($this);

    // Los campos sugeridos salen solos por el nombre.
    $suggested = $this->actingAs($this->owner)->getJson("{$this->api}/lists/{$listId}/fields?source=contacts")->assertOk()->json('suggested');
    expect(collect($suggested)->pluck('growth')->all())->toContain('growth_id', 'name', 'email', 'city');

    ibSettle($this);
    $this->actingAs($this->owner)->putJson("{$this->api}/syncs/contacts", ['list' => ['id' => $listId], 'fields' => $suggested])->assertOk();
    expect($this->base->records[$listId])->toHaveCount(1);
    $cells = $this->base->cells($listId, $existing);
    // Growth no tiene ciudad: la de Base se queda. El ID de Growth y el nombre sí llegan.
    expect($cells)->toMatchArray(['ciudad' => 'Pereira', 'id_en_growth' => 'ct_'.$ana->id, 'nombre' => 'Ana Ruiz']);
    $sync = ($this->in)(fn () => BaseSync::query()->firstOrFail());
    expect(ibLink($this, $sync->id, $ana->id)?->record_id)->toBe($existing);
});

it('después manda solo lo que cambió', function () {
    $ana = ibContact($this, 'Ana', 'ana@correo.co', null, ['city' => 'Manizales']);
    ibConnect($this);
    $sync = ibContactsSync($this);
    $before = count($this->base->callsTo('PATCH', '#/records/batch$#'));

    ($this->in)(fn () => $ana->forceFill(['city' => 'Pereira'])->save());
    $this->travel(30)->seconds();
    Artisan::call('igr:base:sync', ['--sync' => true]);

    $patches = array_slice($this->base->callsTo('PATCH', '#/records/batch$#'), $before);
    expect($patches)->toHaveCount(1);
    $cityField = $this->base->fieldId($sync->list_id, 'ciudad');
    expect($patches[0]['body']['items'][0]['data'])->toBe(['f'.$cityField => 'Pereira']);

    // Sin cambios, no se llama a Base.
    $this->travel(30)->seconds();
    Artisan::call('igr:base:sync', ['--sync' => true]);
    expect(count($this->base->callsTo('PATCH', '#/records/batch$#')))->toBe($before + 1);
});

it('trae de vuelta lo que se cambia en Base y no aplica el eco de lo que Growth mandó', function () {
    $ana = ibContact($this, 'Ana', 'ana@correo.co', null, ['city' => 'Manizales']);
    ibConnect($this);
    $sync = ibContactsSync($this);
    $recordId = ibLink($this, $sync->id, $ana->id)->record_id;
    expect($this->base->webhooks)->toHaveCount(1);
    $secret = ibSecret($this);

    // El eco: Base avisa el valor que Growth acaba de mandar.
    Queue::fake();
    ibDeliver($this, $this->base->delivery($secret, 'record.updated', $sync->list_id, $recordId, ['ciudad' => 'Manizales'],
        [['slug' => 'ciudad', 'before' => null, 'after' => 'Manizales']]))->assertOk();
    Queue::assertNothingPushed();
    // Un campo que solo va de Growth a Base (el correo) tampoco vuelve.
    ibDeliver($this, $this->base->delivery($secret, 'record.updated', $sync->list_id, $recordId, ['correo' => 'otro@correo.co'],
        [['slug' => 'correo', 'before' => 'ana@correo.co', 'after' => 'otro@correo.co']]))->assertOk();
    Queue::assertNothingPushed();
    // Un cambio de verdad sí.
    ibDeliver($this, $this->base->delivery($secret, 'record.updated', $sync->list_id, $recordId, ['ciudad' => 'Pereira'],
        [['slug' => 'ciudad', 'before' => 'Manizales', 'after' => 'Pereira']]))->assertOk();
    Queue::assertPushed(ApplyBaseChangeJob::class, 1);
});

it('aplica en el cliente el cambio que llega de Base, una sola vez', function () {
    $ana = ibContact($this, 'Ana', 'ana@correo.co', null, ['city' => 'Manizales']);
    ibConnect($this);
    $sync = ibContactsSync($this);
    $recordId = ibLink($this, $sync->id, $ana->id)->record_id;
    $delivery = $this->base->delivery(ibSecret($this), 'record.updated', $sync->list_id, $recordId, ['ciudad' => 'Pereira', 'nombre' => 'Ana María Ruiz'],
        [['slug' => 'ciudad', 'before' => 'Manizales', 'after' => 'Pereira'], ['slug' => 'nombre', 'before' => 'Ana Ruiz', 'after' => 'Ana María Ruiz']], 'evt_1');

    ibDeliver($this, $delivery, 'whd_1')->assertOk();
    $fresh = ($this->in)(fn () => Contact::query()->findOrFail($ana->id));
    expect($fresh->city)->toBe('Pereira')->and($fresh->first_name)->toBe('Ana María')->and($fresh->last_name)->toBe('Ruiz');
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'contact.updated')->count())->toBe(1);

    // El mismo aviso otra vez (Base reintenta): no se aplica dos veces.
    ($this->in)(fn () => $fresh->forceFill(['city' => 'Cali'])->save());
    ibDeliver($this, $delivery)->assertOk();
    expect(($this->in)(fn () => Contact::query()->findOrFail($ana->id))->city)->toBe('Cali');
    // Base dice cuál aviso es con `X-Webhook-Id`, aunque el cuerpo cambie.
    ibDeliver($this, $this->base->delivery(ibSecret($this), 'record.updated', $sync->list_id, $recordId, ['ciudad' => 'Pereira'],
        [['slug' => 'ciudad', 'before' => 'Manizales', 'after' => 'Pereira']], 'evt_otro'), 'whd_1')->assertOk();
    expect(($this->in)(fn () => Contact::query()->findOrFail($ana->id))->city)->toBe('Cali');

    // Y el envío siguiente no le devuelve a Base lo que vino de Base.
    $before = count($this->base->callsTo('PATCH', '#/records/batch$#'));
    ($this->in)(fn () => DB::table('contacts')->where('id', $ana->id)->update(['city' => 'Pereira', 'updated_at' => now()]));
    $this->travel(30)->seconds();
    Artisan::call('igr:base:sync', ['--sync' => true]);
    expect(count($this->base->callsTo('PATCH', '#/records/batch$#')))->toBe($before);
});

it('rechaza un aviso sin firma o con otra firma y responde 410 a una conexión que no existe', function () {
    $ana = ibContact($this, 'Ana', 'ana@correo.co', null, ['city' => 'Manizales']);
    ibConnect($this);
    $sync = ibContactsSync($this);
    $recordId = ibLink($this, $sync->id, $ana->id)->record_id;
    [$raw] = $this->base->delivery(ibSecret($this), 'record.updated', $sync->list_id, $recordId, ['ciudad' => 'Pereira']);

    ibDeliver($this, [$raw, 't='.time().',v1='.str_repeat('a', 64)])->assertStatus(401);
    ibDeliver($this, $this->base->delivery('otro-secreto', 'record.updated', $sync->list_id, $recordId, ['ciudad' => 'Pereira']))->assertStatus(401);
    expect(($this->in)(fn () => Contact::query()->findOrFail($ana->id))->city)->toBe('Manizales');

    $this->postJson('/webhooks/imagina-base/ibc_01HZZZZZZZZZZZZZZZZZZZZZZZ', [])->assertStatus(410);
});

it('crea en Growth el cliente que se agrega en Base y le devuelve su ID', function () {
    ibConnect($this);
    $sync = ibContactsSync($this, ['create_from_base' => true]);
    $recordId = $this->base->addRecord($sync->list_id, ['nombre' => 'Pedro Pérez', 'correo' => 'pedro@correo.co', 'ciudad' => 'Cali']);

    ibDeliver($this, $this->base->delivery(ibSecret($this), 'record.created', $sync->list_id, $recordId,
        ['nombre' => 'Pedro Pérez', 'correo' => 'pedro@correo.co', 'ciudad' => 'Cali']))->assertOk();

    $pedro = ($this->in)(fn () => Contact::query()->where('email_bidx', BlindIndex::email($this->ws->id, 'pedro@correo.co'))->firstOrFail());
    expect($pedro->first_name)->toBe('Pedro')->and($pedro->city)->toBe('Cali')
        ->and($pedro->first_source['channel'] ?? null)->toBe('imagina_base');
    $link = ibLink($this, $sync->id, $pedro->id);
    expect($link->record_id)->toBe($recordId)->and($link->origin)->toBe('base');

    // El envío siguiente le pone su ID de Growth al registro, sin crear otro.
    $this->travel(30)->seconds();
    Artisan::call('igr:base:sync', ['--sync' => true]);
    expect($this->base->records[$sync->list_id])->toHaveCount(1)
        ->and($this->base->cells($sync->list_id, $recordId)['id_en_imagina_growth'] ?? null)->toBe('ct_'.$pedro->id);

    // Sin «crear desde Base», un registro nuevo no crea nada.
    $this->actingAs($this->owner)->putJson("{$this->api}/syncs/contacts", [
        'list' => ['id' => $sync->list_id],
        'fields' => array_map(fn ($m) => ['growth' => $m['growth'], 'field_id' => $m['field_id'], 'direction' => $m['direction']], $sync->refresh()->mapping()),
        'create_from_base' => false,
    ])->assertOk();
    $other = $this->base->addRecord($sync->list_id, ['correo' => 'nadie@correo.co']);
    ibDeliver($this, $this->base->delivery(ibSecret($this), 'record.created', $sync->list_id, $other, ['correo' => 'nadie@correo.co']))->assertOk();
    expect(($this->in)(fn () => Contact::query()->where('email_bidx', BlindIndex::email($this->ws->id, 'nadie@correo.co'))->exists()))->toBeFalse();
});

it('no crea desde Base sin el ID de Growth emparejado', function () {
    ibConnect($this);
    $this->actingAs($this->owner)->putJson("{$this->api}/syncs/contacts", [
        'list' => ['create' => ['name' => 'Clientes']],
        'fields' => [['growth' => 'email', 'create' => true]],
        'create_from_base' => true,
    ])->assertUnprocessable()->assertJsonValidationErrors('create_from_base');
});

it('toda sincronización lleva el ID de Growth, y sin él no se toca Base (revisión 2026-12)', function () {
    ibConnect($this);
    ibSettle($this);
    $before = count($this->base->calls);
    $this->actingAs($this->owner)->putJson("{$this->api}/syncs/orders", [
        'list' => ['create' => ['name' => 'Pedidos']],
        'fields' => [['growth' => 'number', 'create' => true], ['growth' => 'total', 'create' => true]],
    ])->assertUnprocessable()->assertJsonPath('errors.fields.0', fn ($m) => str_contains($m, 'ID en Imagina Growth') && str_contains($m, 'no duplica'));
    $this->actingAs($this->owner)->putJson("{$this->api}/syncs/contacts", [
        'list' => ['create' => ['name' => 'Clientes']],
        'fields' => [['growth' => 'email', 'create' => true], ['growth' => 'phone', 'create' => true]],
    ])->assertUnprocessable()->assertJsonValidationErrors('fields');
    // Ni la lista ni los campos se crearon a medias.
    expect(array_slice($this->base->calls, $before))->toBe([])->and($this->base->lists)->toBe([])
        ->and(($this->in)(fn () => BaseSync::query()->count()))->toBe(0);
});

it('un alta en lote que se corta no duplica: la siguiente vuelta encuentra los registros por el ID de Growth (revisión 2026-12)', function () {
    foreach (range(1, PushToBase::CREATE_BATCH + 1) as $i) {
        ibContact($this, 'Cliente '.$i, "cliente{$i}@correo.co");
    }
    ibConnect($this);
    // Base crea el primer lote, pero la respuesta no llega.
    $this->base->cutNextCreate = true;
    $sync = ibContactsSync($this);
    expect($this->base->records[$sync->list_id])->toHaveCount(PushToBase::CREATE_BATCH)
        ->and(($this->in)(fn () => BaseRecord::query()->where('sync_id', $sync->id)->whereNotNull('record_id')->count()))->toBe(0);

    // Después de la pausa por la conexión, la vuelta siguiente los encuentra y crea solo el que faltaba.
    $this->travel(3)->minutes();
    Artisan::call('igr:base:sync', ['--sync' => true]);
    expect($this->base->records[$sync->list_id])->toHaveCount(PushToBase::CREATE_BATCH + 1)
        ->and(($this->in)(fn () => BaseRecord::query()->where('sync_id', $sync->id)->whereNotNull('record_id')->count()))->toBe(PushToBase::CREATE_BATCH + 1)
        ->and(($this->in)(fn () => BaseRecord::query()->where('sync_id', $sync->id)->distinct()->count('record_id')))->toBe(PushToBase::CREATE_BATCH + 1);
    // Ningún lote de altas pasa de `CREATE_BATCH`.
    $sizes = array_map(fn ($c) => count((array) ($c['body']['items'] ?? [])), $this->base->callsTo('POST', '#^/lists/\d+/records/batch$#'));
    expect(max($sizes))->toBeLessThanOrEqual(PushToBase::CREATE_BATCH)->and($sizes)->toBe([PushToBase::CREATE_BATCH, 1]);
});

it('«record.deleted» sin el sobre de la lista también suelta el enlace (revisión 2026-12)', function () {
    $ana = ibContact($this, 'Ana', 'ana@correo.co');
    ibConnect($this);
    $sync = ibContactsSync($this);
    $recordId = ibLink($this, $sync->id, $ana->id)->record_id;
    unset($this->base->records[$sync->list_id][$recordId]);
    [$raw] = $this->base->delivery(ibSecret($this), 'record.deleted', $sync->list_id, $recordId);
    $body = json_decode($raw, true);
    unset($body['list']);
    $raw = (string) json_encode($body);
    ibDeliver($this, [$raw, BaseSignature::sign($raw, ibSecret($this))])->assertOk();
    expect(ibLink($this, $sync->id, $ana->id))->record_id->toBeNull()->error->toBe(BaseRecord::DELETED);
});

it('un registro borrado en Base no se vuelve a crear hasta «Volver a enviar»', function () {
    $ana = ibContact($this, 'Ana', 'ana@correo.co');
    ibConnect($this);
    $sync = ibContactsSync($this);
    $recordId = ibLink($this, $sync->id, $ana->id)->record_id;
    unset($this->base->records[$sync->list_id][$recordId]);
    ibDeliver($this, $this->base->delivery(ibSecret($this), 'record.deleted', $sync->list_id, $recordId))->assertOk();
    expect(ibLink($this, $sync->id, $ana->id))->record_id->toBeNull()->error->toBe(BaseRecord::DELETED);

    ($this->in)(fn () => $ana->forceFill(['city' => 'Pereira'])->save());
    $this->travel(30)->seconds();
    Artisan::call('igr:base:sync', ['--sync' => true]);
    expect($this->base->records[$sync->list_id])->toHaveCount(0);
    expect($this->actingAs($this->owner)->getJson($this->api)->json('sources.0.sync.counts.deleted'))->toBe(1);

    $this->actingAs($this->owner)->postJson("{$this->api}/syncs/contacts/retry")->assertOk();
    expect($this->base->records[$sync->list_id])->toHaveCount(1)
        ->and(ibLink($this, $sync->id, $ana->id)->record_id)->not->toBeNull();
});

it('lleva los leads con su cliente y trae el cambio de etapa', function () {
    $ana = ibContact($this, 'Ana', 'ana@correo.co');
    ibConnect($this);
    $contacts = ibContactsSync($this);
    $leadId = ($this->in)(fn () => app(LeadIntake::class)->capture(new LeadIntakeInput($this->ws->id, $ana->id, 'api', 'prueba-1', 'Pintura de fachada', '3500000.00', ['channel' => 'organic_search'])));

    ibSettle($this);
    $this->actingAs($this->owner)->putJson("{$this->api}/syncs/leads", [
        'list' => ['create' => ['name' => 'Oportunidades']],
        'fields' => [
            ['growth' => 'growth_id', 'create' => true],
            ['growth' => 'contact', 'create' => true],
            ['growth' => 'stage', 'create' => true, 'direction' => 'both'],
            ['growth' => 'value', 'create' => true, 'direction' => 'both'],
        ],
    ])->assertOk();
    $leads = ($this->in)(fn () => BaseSync::query()->where('source', 'leads')->firstOrFail());
    $relation = collect($this->base->fields[$leads->list_id])->firstWhere('type', 'relation');
    expect($relation['config']['target_list_id'])->toBe($contacts->list_id);

    $recordId = ibLink($this, $leads->id, $leadId)->record_id;
    $cells = $this->base->cells($leads->list_id, $recordId);
    expect($cells[$relation['slug']])->toBe([ibLink($this, $contacts->id, $ana->id)->record_id]);

    // En Base pasan el lead a «Ganado».
    $stage = collect($this->base->fields[$leads->list_id])->firstWhere('type', 'select');
    $won = collect($stage['config']['options'])->first(fn ($o) => str_contains(mb_strtolower($o['label']), 'ganad'));
    ibDeliver($this, $this->base->delivery(ibSecret($this), 'record.updated', $leads->list_id, $recordId, [$stage['slug'] => $won['value']],
        [['slug' => $stage['slug'], 'before' => null, 'after' => $won['value']]]))->assertOk();
    $lead = ($this->in)(fn () => Lead::query()->findOrFail($leadId));
    expect($lead->stage)->toBe('won');
});

it('lleva solo los pedidos pagados si así se pide', function () {
    $ana = ibContact($this, 'Ana', 'ana@correo.co');
    [$site] = $this->connectedSite($this->ws);
    ($this->in)(function () use ($ana, $site) {
        foreach ([['1001', true], ['1002', false]] as [$number, $paid]) {
            Order::query()->create(['workspace_id' => $this->ws->id, 'site_id' => $site->id, 'external_id' => $number, 'number' => $number,
                'contact_id' => $ana->id, 'status' => $paid ? 'processing' : 'pending', 'is_paid' => $paid, 'created_at' => now(), 'updated_at' => now(), 'projected_at' => now(), 'currency' => 'COP', 'subtotal' => '100000.00',
                'total' => '100000.00', 'total_ws' => '100000.00', 'refunded' => '0.00']);
        }
    });
    ibConnect($this);
    ibSettle($this);
    $this->actingAs($this->owner)->putJson("{$this->api}/syncs/orders", [
        'list' => ['create' => ['name' => 'Pedidos']],
        'fields' => [['growth' => 'growth_id', 'create' => true], ['growth' => 'number', 'create' => true], ['growth' => 'total', 'create' => true]],
        'options' => ['only_paid' => true],
    ])->assertOk();
    $orders = ($this->in)(fn () => BaseSync::query()->where('source', 'orders')->firstOrFail());
    expect($this->base->records[$orders->list_id])->toHaveCount(1);
    $record = array_values($this->base->records[$orders->list_id])[0];
    $cells = $this->base->cells($orders->list_id, $record['id']);
    expect($cells)->toMatchArray(['numero_de_pedido' => '1001'])->and((float) $cells['total'])->toBe(100000.0);
});

it('dice con palabras el pedido que la tienda borró, el que no cuenta en las ventas y un estado propio de la tienda (0.90.0)', function () {
    [$site] = $this->connectedSite($this->ws);
    $site->forceFill(['capabilities' => ['order_statuses' => ['processing' => 'Processing', 'en-taller' => 'En el taller']]])->save();
    ($this->in)(function () use ($site) {
        foreach ([['1', 'processing', null], ['2', 'trash', null], ['3', 'trash', 'completed'], ['4', 'en-taller', null], ['5', 'shipped', null]] as [$number, $status, $excluded]) {
            $order = Order::query()->create(['workspace_id' => $this->ws->id, 'site_id' => $site->id, 'external_id' => $number, 'number' => $number,
                'status' => $status, 'is_paid' => true, 'created_at' => now(), 'updated_at' => now(), 'projected_at' => now(), 'currency' => 'COP', 'subtotal' => '1000.00',
                'total' => '1000.00', 'total_ws' => '1000.00', 'refunded' => '0.00']);
            DB::table('orders')->where('id', $order->id)->update(['excluded_status' => $excluded]);
        }
    });
    ibConnect($this);
    ibSettle($this);
    $this->actingAs($this->owner)->putJson("{$this->api}/syncs/orders", [
        'list' => ['create' => ['name' => 'Pedidos']],
        'fields' => [['growth' => 'growth_id', 'create' => true], ['growth' => 'number', 'create' => true], ['growth' => 'status', 'create' => true]],
    ])->assertOk();
    $orders = ($this->in)(fn () => BaseSync::query()->where('source', 'orders')->firstOrFail());
    $labels = array_column($orders->meta((int) collect($orders->fields)->firstWhere('growth', 'status')['field_id'])['options'], 'label', 'value');
    $seen = [];
    foreach ($this->base->records[$orders->list_id] as $id => $record) {
        $cells = $this->base->cells($orders->list_id, $id);
        $seen[$cells['numero_de_pedido']] = $labels[$cells['estado']] ?? $cells['estado'];
    }
    ksort($seen);
    expect($seen)->toBe([1 => 'Procesando', 2 => 'Borrado en la tienda', 3 => 'No cuenta en tus ventas', 4 => 'En el taller', 5 => 'Enviado']);
});

it('pausa, reanuda y quita una sincronización; desconectar quita el aviso en Base', function () {
    ibContact($this, 'Ana', 'ana@correo.co', null, ['city' => 'Manizales']);
    ibConnect($this);
    ibContactsSync($this);
    expect($this->base->webhooks)->toHaveCount(1);

    $this->actingAs($this->owner)->patchJson("{$this->api}/syncs/contacts", ['enabled' => false])->assertOk()->assertJsonPath('sync.enabled', false);
    expect($this->base->webhooks)->toHaveCount(0);
    $this->actingAs($this->owner)->patchJson("{$this->api}/syncs/contacts", ['enabled' => true])->assertOk();
    expect($this->base->webhooks)->toHaveCount(1);

    $this->actingAs($this->owner)->deleteJson("{$this->api}/syncs/contacts")->assertOk();
    expect(DB::table('base_records')->count())->toBe(0)->and($this->base->webhooks)->toHaveCount(0);

    ibContactsSync($this);
    $this->actingAs($this->owner)->deleteJson("{$this->api}/connection")->assertOk();
    expect($this->base->webhooks)->toHaveCount(0)
        ->and(DB::table('base_connections')->count())->toBe(0)
        ->and(DB::table('base_syncs')->count())->toBe(0);
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'like', 'imagina_base.%')->pluck('action')->all())
        ->toContain('imagina_base.connected', 'imagina_base.sync_saved', 'imagina_base.sync_paused', 'imagina_base.sync_removed', 'imagina_base.disconnected');
});

it('si Base deja de reconocer la llave, la conexión queda con el problema a la vista', function () {
    $ana = ibContact($this, 'Ana', 'ana@correo.co');
    ibConnect($this);
    ibContactsSync($this);
    $this->base->failWith = ['status' => 401, 'code' => 'api_token_invalid'];
    ($this->in)(fn () => $ana->forceFill(['city' => 'Pereira'])->save());
    $this->travel(30)->seconds();
    Artisan::call('igr:base:sync', ['--sync' => true]);

    $show = $this->actingAs($this->owner)->getJson($this->api)->assertOk();
    expect($show->json('connection.status'))->toBe('error')
        ->and($show->json('connection.last_error'))->toContain('llave');
});

it('al borrar los datos de una persona se olvida su registro de Base; al fusionar pasa al que queda', function () {
    $ana = ibContact($this, 'Ana', 'ana@correo.co');
    $ana2 = ibContact($this, 'Ana', 'ana.ruiz@correo.co');
    $luis = ibContact($this, 'Luis', 'luis@correo.co');
    ibConnect($this);
    $sync = ibContactsSync($this);
    expect(DB::table('base_records')->count())->toBe(3);

    // Fusionar: el ganador ya tenía registro, el del perdedor se olvida.
    ($this->in)(fn () => app(MergeContacts::class)->handle($ana, $ana2, 'manual'));
    expect(ibLink($this, $sync->id, $ana2->id))->toBeNull()->and(ibLink($this, $sync->id, $ana->id))->not->toBeNull();

    ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $luis));
    expect(ibLink($this, $sync->id, $luis->id))->toBeNull();
});

it('no deja llevar pedidos a la lista que ya lleva los clientes', function () {
    ibContact($this, 'Ana', 'ana@correo.co');
    ibConnect($this);
    $contacts = ibContactsSync($this);
    $this->actingAs($this->owner)->putJson("{$this->api}/syncs/orders", [
        'list' => ['id' => $contacts->list_id],
        'fields' => [['growth' => 'growth_id', 'create' => true]],
    ])->assertUnprocessable()->assertJsonValidationErrors(['list' => 'Esa lista ya lleva tus clientes. Elige otra o crea una nueva.']);
    expect(($this->in)(fn () => BaseSync::query()->where('source', 'orders')->exists()))->toBeFalse();
});

/*
 * 0.65.1: lo que pide la guía oficial de integraciones de Imagina Base (`imagina-base-integraciones`): la firma con su
 * vector comprobable, los registros sin sobre con las relaciones en `relations`, la prueba («ping»), los cambios
 * vacíos, los valores «Sin repetidos» y los errores del plan y de permisos en palabras.
 */

it('verifica la firma de Base con su ejemplo comprobable', function () {
    $body = '{"id":"evt_1","event":"record.created"}';
    $v1 = '115bde51fb2c7fc8277b572740cbb9251deb60731875941616f563f7bf6cb16d';
    $at = 1767225600;

    expect(BaseSignature::sign($body, 'whsec_ejemplo', $at))->toBe("t={$at},v1={$v1}")
        ->and(BaseSignature::valid($body, "t={$at},v1={$v1}", 'whsec_ejemplo', $at))->toBeTrue()
        // En otro orden, con espacios, en mayúsculas o con otra firma al lado (Base rotando el secreto).
        ->and(BaseSignature::valid($body, "v1={$v1}, t={$at}", 'whsec_ejemplo', $at + 60))->toBeTrue()
        ->and(BaseSignature::valid($body, 't='.$at.',v1='.strtoupper($v1), 'whsec_ejemplo', $at))->toBeTrue()
        ->and(BaseSignature::valid($body, "t={$at},v1=".str_repeat('0', 64).",v1={$v1}", 'whsec_ejemplo', $at))->toBeTrue()
        // Sin el prefijo `whsec_`, con otro cuerpo, vencida o sin `v1`: no.
        ->and(BaseSignature::valid($body, "t={$at},v1={$v1}", 'ejemplo', $at))->toBeFalse()
        ->and(BaseSignature::valid($body.' ', "t={$at},v1={$v1}", 'whsec_ejemplo', $at))->toBeFalse()
        ->and(BaseSignature::valid($body, "t={$at},v1={$v1}", 'whsec_ejemplo', $at + BaseSignature::TOLERANCE + 1))->toBeFalse()
        ->and(BaseSignature::valid($body, "t={$at}", 'whsec_ejemplo', $at))->toBeFalse()
        ->and(BaseSignature::valid($body, "t={$at},v1={$v1}", '', $at))->toBeFalse();
});

it('lee un registro suelto tal cual, con sus valores en data y las relaciones aparte', function () {
    ibContact($this, 'Ana', 'ana@correo.co');
    ibConnect($this);
    $sync = ibContactsSync($this);
    $recordId = array_key_first($this->base->records[$sync->list_id]);
    $record = ($this->in)(fn () => BaseClient::for(BaseConnection::query()->firstOrFail())->record($sync->list_id, $recordId));

    expect($record['id'])->toBe($recordId)
        ->and($record['data'])->toContain('ana@correo.co')
        ->and($record)->toHaveKey('relations');
    expect(($this->in)(fn () => BaseClient::for(BaseConnection::query()->firstOrFail())->record($sync->list_id, 999999)))->toBeNull();
});

it('responde la prueba de Base sin aplicar nada e ignora un cambio sin cambios', function () {
    $ana = ibContact($this, 'Ana', 'ana@correo.co', null, ['city' => 'Manizales']);
    ibConnect($this);
    $sync = ibContactsSync($this);
    $recordId = ibLink($this, $sync->id, $ana->id)->record_id;
    $secret = ibSecret($this);
    $webhookId = (int) array_key_first($this->base->webhooks);

    Queue::fake();
    ibDeliver($this, $this->base->ping($secret, $webhookId))->assertOk();
    // Un PATCH que no cambió nada igual avisa `record.updated` con `changes: []`.
    ibDeliver($this, $this->base->delivery($secret, 'record.updated', $sync->list_id, $recordId, [], []))->assertOk();
    Queue::assertNothingPushed();
    expect(($this->in)(fn () => BaseConnection::query()->firstOrFail()->last_event_at))->not->toBeNull();
});

it('crea en Growth el lead que se agrega en Base con su cliente, leído de las relaciones', function () {
    $ana = ibContact($this, 'Ana', 'ana@correo.co');
    ibConnect($this);
    $contacts = ibContactsSync($this);
    $anaRecord = ibLink($this, $contacts->id, $ana->id)->record_id;
    ibSettle($this);
    $this->actingAs($this->owner)->putJson("{$this->api}/syncs/leads", [
        'list' => ['create' => ['name' => 'Oportunidades']],
        'fields' => [
            ['growth' => 'growth_id', 'create' => true],
            ['growth' => 'contact', 'create' => true],
            ['growth' => 'service', 'create' => true],
        ],
        'create_from_base' => true,
    ])->assertOk();
    $leads = ($this->in)(fn () => BaseSync::query()->where('source', 'leads')->firstOrFail());
    $relation = collect($this->base->fields[$leads->list_id])->firstWhere('type', 'relation');
    $service = collect($this->base->fields[$leads->list_id])->first(fn ($f) => $f['type'] === 'text' && $f['id'] !== $leads->fieldFor('growth_id'));

    // En Base agregan un lead y le ponen a Ana como cliente: Base lo guarda en `relations`, no en `data`.
    $recordId = $this->base->addRecord($leads->list_id, [$relation['slug'] => [$anaRecord], $service['slug'] => 'Pintura de fachada']);
    expect($this->base->records[$leads->list_id][$recordId]['data'])->not->toHaveKey('f'.$relation['id']);
    ibDeliver($this, $this->base->delivery(ibSecret($this), 'record.created', $leads->list_id, $recordId))->assertOk();

    $lead = ($this->in)(fn () => Lead::query()->where('contact_id', $ana->id)->firstOrFail());
    expect(ibLink($this, $leads->id, $lead->id)->record_id)->toBe($recordId)
        ->and(($this->in)(fn () => Contact::query()->count()))->toBe(1);
});

it('si el alta choca con un registro que ya tiene ese ID, lo enlaza y lo llena en la misma vuelta', function () {
    $ana = ibContact($this, 'Ana', 'ana@correo.co', null, ['city' => 'Manizales']);
    ibConnect($this);
    // Otra vuelta (o un alta que se cortó) dejó a Ana en Base justo antes de este lote.
    $this->base->beforeCreate = function (FakeBase $base, int $listId) use ($ana) {
        $base->addRecord($listId, ['id_en_imagina_growth' => 'ct_'.$ana->id]);
    };
    $sync = ibContactsSync($this);

    expect($this->base->records[$sync->list_id])->toHaveCount(1);
    $recordId = (int) array_key_first($this->base->records[$sync->list_id]);
    $link = ibLink($this, $sync->id, $ana->id);
    expect($link->record_id)->toBe($recordId)->and($link->error)->toBeNull()->and($link->failed_at)->toBeNull()
        ->and($this->base->cells($sync->list_id, $recordId))->toMatchArray(['correo' => 'ana@correo.co', 'ciudad' => 'Manizales']);
    $sync->refresh();
    expect($sync->last_error)->toBeNull()
        ->and($sync->stats['last_run'])->toMatchArray(['created' => 0, 'linked' => 1, 'failed' => 0]);
});

it('con el plan de Base sin lugar lo dice en palabras y espera antes de volver a pedir', function () {
    ibContact($this, 'Ana', 'ana@correo.co');
    ibConnect($this);
    $this->base->recordLimit = 0;
    $sync = ibContactsSync($this);

    expect($this->base->records[$sync->list_id])->toHaveCount(0)
        ->and($sync->last_error)->toContain('límite de registros')
        ->and($sync->paused_until?->greaterThan(now()->addMinutes(25)))->toBeTrue();
    // La conexión sigue bien: no es la llave.
    expect(($this->in)(fn () => BaseConnection::query()->firstOrFail()->status))->toBe('active');
});

it('sin permiso para crear listas o campos en Base lo dice claro', function () {
    ibConnect($this);
    $this->base->capabilities = [];
    ibSettle($this);
    $this->actingAs($this->owner)->putJson("{$this->api}/syncs/contacts", [
        'list' => ['create' => ['name' => 'Clientes de Growth']],
        'fields' => [['growth' => 'growth_id', 'create' => true], ['growth' => 'email', 'create' => true]],
    ])->assertUnprocessable()->assertJsonPath('errors.list.0', fn ($m) => str_contains($m, '«Gestionar listas»'));

    $this->base->capabilities = ['manage_lists'];
    $this->actingAs($this->owner)->putJson("{$this->api}/syncs/contacts", [
        'list' => ['create' => ['name' => 'Clientes de Growth']],
        'fields' => [['growth' => 'growth_id', 'create' => true], ['growth' => 'email', 'create' => true]],
    ])->assertUnprocessable()->assertJsonPath('errors.list.0', fn ($m) => str_contains($m, '«Gestionar campos»'));
});

it('traduce los errores de Base a palabras y quita los datos de personas', function () {
    $repeated = new BaseApiException('validation_failed', 'Datos del registro inválidos', 400, null, ['correo' => '«ana@… » ya está en otro registro']);
    expect((new BaseApiException('api_token_invalid', 'x', 401))->words())->toContain('plan de Base no trae la API')
        ->and((new BaseApiException('api_read_only', 'x', 403))->words())->toContain('«Leer y escribir»')
        ->and((new BaseApiException('api_route_not_allowed', 'x', 403))->isReadOnly())->toBeFalse()
        ->and((new BaseApiException('api_route_not_allowed', 'x', 403))->words())->toContain('no deja hacer esto por la API')
        ->and((new BaseApiException('managed_field_locked', 'x', 403))->words())->toContain('lo maneja Imagina Base')
        ->and((new BaseApiException('forbidden_create', 'Tu rol no puede crear registros en esta lista', 403))->words())->toBe('Tu rol no puede crear registros en esta lista')
        ->and($repeated->words())->toContain('ya está en otro registro');

    // Base cita el valor repetido en el mensaje: no queda en Growth.
    $this->base->failWith = ['status' => 400, 'code' => 'validation_failed', 'message' => 'Datos del registro inválidos', 'errors' => ['correo' => '«ana@correo.co» ya está en otro registro: «Correo» no admite valores repetidos.']];
    try {
        ($this->in)(fn () => (new BaseClient(FakeBase::URL.'/api/v1', FakeBase::TOKEN))->lists());
        $this->fail('Base debía responder con un error');
    } catch (BaseApiException $e) {
        expect($e->errorCode)->toBe('validation_failed')
            ->and($e->errors)->toHaveKey('correo')
            ->and($e->errors['correo'])->not->toContain('ana@correo.co')
            ->and($e->words())->toContain('no admite valores repetidos');
    }
});

it('un aviso firmado sin `id` no se repite cambiando `X-Webhook-Id`, y uno en curso no se aplica dos veces (0.67.0, auditoría C10)', function () {
    $ana = ibContact($this, 'Ana', 'ana@correo.co', null, ['city' => 'Manizales']);
    ibConnect($this);
    $sync = ibContactsSync($this);
    $recordId = ibLink($this, $sync->id, $ana->id)->record_id;
    [$raw] = $this->base->delivery(ibSecret($this), 'record.updated', $sync->list_id, $recordId, ['ciudad' => 'Pereira'],
        [['slug' => 'ciudad', 'before' => 'Manizales', 'after' => 'Pereira']]);
    $body = (array) json_decode($raw, true);
    unset($body['id']);
    $raw = (string) json_encode($body);
    $signed = [$raw, BaseSignature::sign($raw, ibSecret($this))];

    Queue::fake();
    ibDeliver($this, $signed, 'whd_a')->assertOk();
    // La misma entrega capturada, con otra cabecera (que no va firmada): no entra otra vez.
    ibDeliver($this, $signed, 'whd_b')->assertOk();
    ibDeliver($this, $signed)->assertOk();
    Queue::assertPushed(ApplyBaseChangeJob::class, 1);

    // Una entrega igual que llega mientras la primera sigue (la clave ya está apartada): tampoco.
    $body['id'] = 'evt_en_curso';
    $raw = (string) json_encode($body);
    $connection = ($this->in)(fn () => BaseConnection::query()->firstOrFail());
    Cache::add(RedisKey::for($connection->workspace_id, 'ibase:wh:'.sha1('b:evt_en_curso')), 1, now()->addMinute());
    ibDeliver($this, [$raw, BaseSignature::sign($raw, ibSecret($this))])->assertOk();
    Queue::assertPushed(ApplyBaseChangeJob::class, 1);
});
