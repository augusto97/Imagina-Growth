<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\PackageMovement;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Packages\ApplyPackagePayment;
use App\Domain\Bookings\Packages\PurchaseList;
use App\Domain\Bookings\Rules\BookingRules;
use Carbon\CarbonImmutable;

require_once __DIR__.'/../Feature/Bookings/PackageFixtures.php';
require_once __DIR__.'/../Feature/Api/ApiHelpers.php';

/*
 * Los paquetes de sesiones (0.83.0) no cruzan negocios: ni verlos, ni venderlos, ni usarlos, ni arreglarlos, ni activarlos con un trabajo
 * que lleve el espacio de trabajo de otro.
 */

it('un negocio no ve, no vende, no usa ni toca los paquetes de otro', function () {
    packageSetup($this); // el otro negocio, con un paquete vendido y uno por pagar
    $theirs = packageManual($this);
    $sale = packageLink($this);
    $a = packageAppointment($this, packageBook($this));
    $me = $this->userWith2fa();
    $mine = $this->workspaceFor($me, 'Mi negocio');
    $mine->forceFill(['timezone' => 'America/Bogota', 'country' => 'CO', 'currency' => 'COP'])->save();
    $luz = bookingContact($mine, ['first_name' => 'Luz', 'email' => 'luz@example.com', 'phone' => '+573009998877']);
    $service = bookingService($mine);
    $own = bookingIn($mine, fn () => BookingPackage::query()->create(['workspace_id' => $mine->id, 'name' => 'Mío', 'service_ids' => [$service->id], 'sessions' => 3, 'price' => '100000']));

    $this->actingAs($me);
    foreach (["/api/w/{$mine->publicId()}/bookings", $this->base] as $base) {
        $package = "{$base}/packages/{$this->package->publicId()}";
        $purchase = "{$base}/package-purchases/{$theirs->publicId()}";
        $this->patchJson($package, ['price' => 1])->assertNotFound();
        $this->deleteJson($package)->assertNotFound();
        $this->postJson("{$package}/state", ['state' => 'archive'])->assertNotFound();
        $this->postJson("{$package}/sell", ['contact' => $luz->publicId()])->assertNotFound();
        $this->postJson("{$package}/register", ['contact' => $luz->publicId(), 'amount' => 1, 'method' => 'cash'])->assertNotFound();
        $this->getJson("{$base}/packages/for/{$this->ana->publicId()}")->assertNotFound();
        $this->getJson($purchase)->assertNotFound();
        $this->postJson("{$purchase}/adjust", ['amount' => 5, 'reason' => 'x'])->assertNotFound();
        $this->postJson("{$purchase}/expiry", ['until' => null, 'reason' => 'x'])->assertNotFound();
        $this->postJson("{$purchase}/refund", ['amount' => 0])->assertNotFound();
        $this->postJson("{$base}/appointments/{$a->publicId()}/package-return", ['reason' => 'x'])->assertNotFound();
    }
    $api = "/api/w/{$mine->publicId()}/bookings";
    // Mi paquete para su persona, o con su servicio.
    $this->postJson("{$api}/packages/{$own->publicId()}/sell", ['contact' => $this->ana->publicId()])->assertNotFound();
    $this->postJson("{$api}/packages", ['name' => 'x', 'service_ids' => [$this->service->publicId()], 'sessions' => 4, 'price' => 1000, 'valid_days' => null, 'return_hours' => null])->assertUnprocessable()->assertJsonValidationErrorFor('service_ids');
    $this->getJson("{$api}/packages")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->publicId());
    $this->getJson("{$api}/package-purchases")->assertOk()->assertJsonPath('data', [])->assertJsonPath('counts.all', 0)->assertJsonPath('counts.pending', 0);
    $this->getJson("{$api}/package-purchases?package={$this->package->publicId()}")->assertNotFound();

    // Las reglas y la lista, con mi espacio de trabajo, no ven los de ellos.
    expect(bookingIn($mine, fn () => app(BookingRules::class)->decide($mine, $service, $this->ana, 'link', 'link')->payment))->not->toBe('package')
        ->and(bookingIn($mine, fn () => app(PurchaseList::class)->query($mine)->count()))->toBe(0)
        ->and(bookingIn($mine, fn () => [PackagePurchase::query()->count(), PackageMovement::query()->count()]))->toBe([0, 0]);

    // Un trabajo con mi espacio de trabajo y su enlace no activa nada.
    $sale->link->forceFill(['status' => 'paid', 'paid_at' => now(), 'paid_amount' => '450000'])->save();
    ApplyPackagePayment::dispatchSync($mine->id, $sale->link->id);
    expect(packageOf($theirs))->toBe(['active', 9])->and($sale->purchase->refresh()->status)->toBe('pending')
        ->and(app(MoneyGenerated::class)->forWorkspace($mine, CarbonImmutable::now()->startOfMonth(), CarbonImmutable::now()->addDay())['store_total'])->toBe('0.00');
});

it('el archivo, los grupos, la API, «Vendido en paquetes» y la historia no traen los paquetes de otro negocio', function () {
    packageSetup($this); // el otro negocio, con un paquete vendido y usado
    $theirs = packageManual($this);
    packageBook($this);
    $me = $this->userWith2fa();
    $mine = $this->workspaceFor($me, 'Mi negocio');
    $mine->forceFill(['timezone' => 'America/Bogota', 'country' => 'CO', 'currency' => 'COP'])->save();
    bookingContact($mine, ['first_name' => 'Luz', 'email' => 'luz@example.com', 'phone' => '+573009998877']);
    $api = "/api/w/{$mine->publicId()}";
    $this->actingAs($me);

    expect(substr_count(trim($this->get("{$api}/bookings/package-purchases/export")->assertOk()->streamedContent()), "\n"))->toBe(0, 'solo los encabezados');
    $this->get("{$api}/bookings/package-purchases/export?package={$this->package->publicId()}")->assertNotFound();
    $this->get("{$this->base}/package-purchases/export")->assertNotFound();
    $this->getJson("{$api}/bookings/metrics?days=30")->assertOk()->assertJsonMissingPath('payments.packages');
    $this->getJson("{$api}/contacts/{$this->ana->publicId()}/timeline?groups[]=servicios")->assertNotFound();
    foreach ([['has_package', 'is_true', null], ['package_left', 'gte', 1], ['package_expires', 'within_next_days', 365], ['package_finished', 'is_true', null]] as [$field, $operator, $value]) {
        $this->postJson("{$api}/segments/preview", ['definition' => ['op' => 'and', 'conditions' => [['type' => 'service', 'field' => $field, 'operator' => $operator] + ($value !== null ? ['value' => $value] : [])]]])
            ->assertOk()->assertJsonPath('count', 0);
    }
    expect(array_column($this->getJson("{$api}/segments/options")->assertOk()->json('service_fields'), 'key'))->not->toContain('has_package');

    $headers = apiHeaders(apiToken($mine, ['appointments:read'])[0]);
    $this->app['auth']->forgetGuards();
    foreach (['booking-packages', 'package-purchases', 'package-purchases?contact_id='.$this->ana->publicId(), 'package-purchases?package_id='.$this->package->publicId()] as $path) {
        $this->getJson('/api/v1/'.$path, $headers)->assertOk()->assertJsonPath('data', []);
    }
    $this->getJson('/api/v1/package-purchases/'.$theirs->publicId(), $headers)->assertNotFound();
});
