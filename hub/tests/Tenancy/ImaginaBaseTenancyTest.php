<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\ImaginaBase\Actions\PushToBase;
use App\Domain\ImaginaBase\Models\BaseConnection;
use App\Domain\ImaginaBase\Models\BaseRecord;
use App\Domain\ImaginaBase\Models\BaseSync;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\ImaginaBase\Support\FakeBase;

/*
 * Imagina Base (0.64.0) entre espacios de trabajo: la conexión, las listas y los registros de A no se ven ni se cambian
 * desde B; el aviso de la conexión de A solo toca los clientes de A, aunque traiga una lista o un registro de B; y la
 * misma persona en A y en B va a la lista de cada uno.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-07-12 10:00:00', 'America/Bogota'));
    $this->base = FakeBase::install();
    $this->ownerA = $this->userWith2fa();
    $this->wsA = $this->workspaceFor($this->ownerA, 'Tienda A');
    $this->ownerB = $this->userWith2fa();
    $this->wsB = $this->workspaceFor($this->ownerB, 'Tienda B');
    $this->apiA = "/api/w/{$this->wsA->publicId()}/integrations/imagina-base";
    $this->apiB = "/api/w/{$this->wsB->publicId()}/integrations/imagina-base";
    $this->anaA = ibtContact($this->wsA, 'Manizales');
    $this->anaB = ibtContact($this->wsB, 'Cali');
});

function ibtContact($ws, string $city): Contact
{
    return app(CurrentWorkspace::class)->run($ws, fn () => Contact::query()->create([
        'workspace_id' => $ws->id, 'first_name' => 'Ana', 'last_name' => 'Ruiz', 'country' => 'CO', 'city' => $city,
        'email' => 'ana@correo.co', 'email_bidx' => BlindIndex::email($ws->id, 'ana@correo.co'),
    ]));
}

/** Conecta y sincroniza los clientes de un espacio de trabajo con una lista nueva. */
function ibtSync($test, $owner, string $api, string $listName): void
{
    $test->actingAs($owner)->postJson("{$api}/connection", ['token' => FakeBase::TOKEN])->assertCreated();
    $test->travel(PushToBase::SETTLE_SECONDS + 5)->seconds();
    $test->actingAs($owner)->putJson("{$api}/syncs/contacts", [
        'list' => ['create' => ['name' => $listName]],
        'fields' => [['growth' => 'growth_id', 'create' => true], ['growth' => 'email', 'create' => true], ['growth' => 'city', 'create' => true, 'direction' => 'both']],
    ])->assertOk();
}

/** @return array{0: BaseConnection, 1: BaseSync, 2: BaseRecord} */
function ibtState($ws, Contact $contact): array
{
    return app(CurrentWorkspace::class)->run($ws, function () use ($contact) {
        $sync = BaseSync::query()->firstOrFail();

        return [BaseConnection::query()->firstOrFail(), $sync, BaseRecord::query()->where('sync_id', $sync->id)->where('source_id', $contact->id)->firstOrFail()];
    });
}

function ibtCity($ws, Contact $contact): ?string
{
    return app(CurrentWorkspace::class)->run($ws, fn () => Contact::query()->findOrFail($contact->id)->city);
}

it('B no ve ni cambia la conexión ni las sincronizaciones de A', function () {
    ibtSync($this, $this->ownerA, $this->apiA, 'Clientes A');

    $show = $this->actingAs($this->ownerB)->getJson($this->apiB)->assertOk();
    expect($show->json('connection'))->toBeNull()
        ->and(collect($show->json('sources'))->pluck('sync')->filter()->all())->toBe([]);

    foreach ([['get', $this->apiA], ['get', "{$this->apiA}/lists"], ['delete', "{$this->apiA}/connection"], ['post', "{$this->apiA}/syncs/contacts/retry"],
        ['post', "{$this->apiA}/syncs/contacts/run"], ['patch', "{$this->apiA}/syncs/contacts"], ['delete', "{$this->apiA}/syncs/contacts"]] as [$method, $url]) {
        $status = $this->actingAs($this->ownerB)->json(strtoupper($method), $url, ['enabled' => false])->status();
        expect($status)->toBeIn([403, 404]);
    }
    // Desde su propio espacio, B no tiene nada que pausar, reintentar ni quitar.
    $this->actingAs($this->ownerB)->postJson("{$this->apiB}/syncs/contacts/retry")->assertNotFound();
    $this->actingAs($this->ownerB)->patchJson("{$this->apiB}/syncs/contacts", ['enabled' => false])->assertNotFound();
    $this->actingAs($this->ownerB)->putJson("{$this->apiB}/syncs/contacts", ['list' => ['create' => ['name' => 'X']], 'fields' => [['growth' => 'email', 'create' => true]]])
        ->assertUnprocessable()->assertJsonValidationErrors('connection');

    expect(DB::table('base_connections')->count())->toBe(1)
        ->and(app(CurrentWorkspace::class)->run($this->wsA, fn () => BaseSync::query()->firstOrFail()->enabled))->toBeTrue();
});

it('la misma persona en A y en B va a la lista de cada uno, con su propio ID', function () {
    ibtSync($this, $this->ownerA, $this->apiA, 'Clientes A');
    ibtSync($this, $this->ownerB, $this->apiB, 'Clientes B');
    [, $syncA, $recA] = ibtState($this->wsA, $this->anaA);
    [, $syncB, $recB] = ibtState($this->wsB, $this->anaB);

    expect($syncA->list_id)->not->toBe($syncB->list_id)
        ->and($this->base->records[$syncA->list_id])->toHaveCount(1)
        ->and($this->base->records[$syncB->list_id])->toHaveCount(1)
        ->and($this->base->cells($syncA->list_id, $recA->record_id)['ciudad'])->toBe('Manizales')
        ->and($this->base->cells($syncB->list_id, $recB->record_id)['ciudad'])->toBe('Cali')
        ->and($this->base->cells($syncB->list_id, $recB->record_id)['id_en_imagina_growth'])->toBe('ct_'.$this->anaB->id);
});

it('el aviso de la conexión de A no toca los clientes de B, aunque traiga su lista o su registro', function () {
    ibtSync($this, $this->ownerA, $this->apiA, 'Clientes A');
    ibtSync($this, $this->ownerB, $this->apiB, 'Clientes B');
    [$connA, $syncA, $recA] = ibtState($this->wsA, $this->anaA);
    [$connB, $syncB, $recB] = ibtState($this->wsB, $this->anaB);
    $deliver = function (BaseConnection $to, array $delivery) {
        [$raw, $signature] = $delivery;

        return $this->call('POST', "/webhooks/imagina-base/{$to->publicId()}", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_SIGNATURE' => $signature], $raw);
    };
    $secretA = (string) app(CurrentWorkspace::class)->run($this->wsA, fn () => $connA->webhookSecret());
    $change = [['slug' => 'ciudad', 'before' => 'Cali', 'after' => 'Bogotá']];

    // Firmado con el secreto de A, por la URL de A, con la lista y el registro de B.
    $deliver($connA, $this->base->delivery($secretA, 'record.updated', $syncB->list_id, $recB->record_id, ['ciudad' => 'Bogotá'], $change))->assertOk();
    // Firmado con el secreto de A, por la URL de B.
    $deliver($connB, $this->base->delivery($secretA, 'record.updated', $syncB->list_id, $recB->record_id, ['ciudad' => 'Bogotá'], $change))->assertStatus(401);
    // Un registro nuevo de la lista de B por la URL de A no crea nada en ninguno.
    $deliver($connA, $this->base->delivery($secretA, 'record.created', $syncB->list_id, 999999, ['correo' => 'otra@correo.co', 'ciudad' => 'Bogotá']))->assertOk();

    expect(ibtCity($this->wsB, $this->anaB))->toBe('Cali')
        ->and(ibtCity($this->wsA, $this->anaA))->toBe('Manizales')
        ->and(DB::table('contacts')->where('email_bidx', BlindIndex::email($this->wsA->id, 'otra@correo.co'))->exists())->toBeFalse()
        ->and(DB::table('contacts')->where('email_bidx', BlindIndex::email($this->wsB->id, 'otra@correo.co'))->exists())->toBeFalse();

    // Y el aviso de A con su propio registro sí cambia a A, solo a A.
    $deliver($connA, $this->base->delivery($secretA, 'record.updated', $syncA->list_id, $recA->record_id, ['ciudad' => 'Pereira'],
        [['slug' => 'ciudad', 'before' => 'Manizales', 'after' => 'Pereira']]))->assertOk();
    expect(ibtCity($this->wsA, $this->anaA))->toBe('Pereira')->and(ibtCity($this->wsB, $this->anaB))->toBe('Cali');
});

it('desconectar A no quita el aviso ni la conexión de B', function () {
    ibtSync($this, $this->ownerA, $this->apiA, 'Clientes A');
    ibtSync($this, $this->ownerB, $this->apiB, 'Clientes B');
    expect($this->base->webhooks)->toHaveCount(2);

    $this->actingAs($this->ownerA)->deleteJson("{$this->apiA}/connection")->assertOk();
    expect($this->base->webhooks)->toHaveCount(1)
        ->and(DB::table('base_connections')->where('workspace_id', $this->wsB->id)->count())->toBe(1)
        ->and(DB::table('base_syncs')->where('workspace_id', $this->wsB->id)->count())->toBe(1)
        ->and(DB::table('base_records')->where('workspace_id', $this->wsB->id)->count())->toBe(1);
});
