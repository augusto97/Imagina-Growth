<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactNotDuplicate;
use App\Domain\Contacts\Queries\PossibleDuplicates;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;

/* Posibles duplicados con «Fusionar» y «No es la misma persona» (0.33.0, revisión de módulos K15). */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->base = "/api/w/{$this->ws->publicId()}";
    $this->person = function (string $name, array $data, ?string $city = null): string {
        $id = $this->actingAs($this->owner)->postJson("{$this->base}/contacts", ['name' => $name, ...$data])->assertCreated()->json('id');
        if ($city !== null) {
            app(CurrentWorkspace::class)->run($this->ws, fn () => Contact::findByPublicId($id)?->forceFill(['city' => $city])->save());
        }

        return $id;
    };
});

it('sugiere a quien tiene el mismo nombre, primero la de la misma ciudad, y nunca a alguien con otro apellido', function () {
    $ana = ($this->person)('Ana Ruiz', ['phone' => '+57 300 111 2222'], 'Manizales');
    $sameCity = ($this->person)('ana ruíz', ['email' => 'ana.ruiz@ejemplo.com'], 'Manizales');
    $middle = ($this->person)('Ana María Ruiz', ['email' => 'anamaria@ejemplo.com'], 'Pereira');
    ($this->person)('Ana Rueda', ['email' => 'rueda@ejemplo.com']);
    ($this->person)('Ana', ['email' => 'ana@ejemplo.com']);

    $res = $this->actingAs($this->owner)->getJson("{$this->base}/contacts/{$ana}/duplicates")->assertOk();

    expect(array_column($res->json('data'), 'id'))->toBe([$sameCity, $middle])
        ->and($res->json('data.0.same_city'))->toBeTrue()
        ->and($res->json('data.1.same_city'))->toBeFalse()
        ->and($res->json('data.0.email'))->toBe('ana.ruiz@ejemplo.com')
        ->and($res->json('data.0'))->toHaveKeys(['name', 'phone', 'city', 'orders_count']);
});

it('un nombre de una sola palabra no sugiere a nadie', function () {
    $ana = ($this->person)('Ana', ['phone' => '+57 300 111 2222']);
    ($this->person)('Ana', ['email' => 'ana@ejemplo.com']);

    $this->actingAs($this->owner)->getJson("{$this->base}/contacts/{$ana}/duplicates")->assertOk()->assertJsonCount(0, 'data');
});

it('«No es la misma persona» no la vuelve a sugerir desde ninguno de los dos perfiles y queda en la auditoría', function () {
    $ana = ($this->person)('Ana Ruiz', ['phone' => '+57 300 111 2222']);
    $other = ($this->person)('Ana Ruiz', ['email' => 'otra.ana@ejemplo.com']);

    $this->actingAs($this->owner)->postJson("{$this->base}/contacts/{$other}/duplicates/dismiss", ['other_id' => $ana])->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->base}/contacts/{$other}/duplicates/dismiss", ['other_id' => $ana])->assertOk();

    $this->actingAs($this->owner)->getJson("{$this->base}/contacts/{$ana}/duplicates")->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($this->owner)->getJson("{$this->base}/contacts/{$other}/duplicates")->assertOk()->assertJsonCount(0, 'data');
    expect(DB::table('contact_not_duplicates')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'contact.not_duplicate')->count())->toBe(1);
    $this->actingAs($this->owner)->postJson("{$this->base}/contacts/{$ana}/duplicates/dismiss", ['other_id' => $ana])->assertStatus(422);
});

it('después de fusionar, la persona unida ya no aparece', function () {
    $ana = ($this->person)('Ana Ruiz', ['phone' => '+57 300 111 2222']);
    $other = ($this->person)('Ana Ruiz', ['email' => 'ana.ruiz@ejemplo.com']);
    $this->actingAs($this->owner)->getJson("{$this->base}/contacts/{$ana}/duplicates")->assertOk()->assertJsonCount(1, 'data');

    $this->actingAs($this->owner)->postJson("{$this->base}/contacts/{$ana}/merge", ['other_id' => $other])->assertOk();

    $this->actingAs($this->owner)->getJson("{$this->base}/contacts/{$ana}/duplicates")->assertOk()->assertJsonCount(0, 'data');
});

it('solo quien puede fusionar ve y descarta duplicados', function () {
    $ana = ($this->person)('Ana Ruiz', ['phone' => '+57 300 111 2222']);
    $other = ($this->person)('Ana Ruiz', ['email' => 'ana.ruiz@ejemplo.com']);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);

    $this->actingAs($agent)->getJson("{$this->base}/contacts/{$ana}/duplicates")->assertForbidden();
    $this->actingAs($agent)->postJson("{$this->base}/contacts/{$ana}/duplicates/dismiss", ['other_id' => $other])->assertForbidden();
});

it('compara nombres sin tildes, mayúsculas ni signos', function () {
    expect(PossibleDuplicates::words('  José-Luis  PÉREZ '))->toBe(['jose', 'luis', 'perez'])
        ->and(PossibleDuplicates::sameName(['ana', 'ruiz'], ['ana', 'maria', 'ruiz']))->toBeTrue()
        ->and(PossibleDuplicates::sameName(['ana', 'ruiz'], ['ana', 'rueda']))->toBeFalse()
        ->and(PossibleDuplicates::sameName(['ana'], ['ana']))->toBeFalse()
        ->and(ContactNotDuplicate::pair('ct_b', 'ct_a'))->toBe(['ct_a', 'ct_b']);
});

it('borrar los datos de una persona borra también sus pares de «No es la misma»', function () {
    $ana = ($this->person)('Ana Ruiz', ['phone' => '+57 300 111 2222']);
    $other = ($this->person)('Ana Ruiz', ['email' => 'otra.ana@ejemplo.com']);
    $this->actingAs($this->owner)->postJson("{$this->base}/contacts/{$ana}/duplicates/dismiss", ['other_id' => $other])->assertOk();

    app(CurrentWorkspace::class)->run($this->ws, function () use ($other) {
        $contact = Contact::findByPublicId($other);
        expect($contact)->not->toBeNull();
        app(DeleteContactData::class)->handle($this->ws, $contact);
    });

    expect(DB::table('contact_not_duplicates')->count())->toBe(0);
});
