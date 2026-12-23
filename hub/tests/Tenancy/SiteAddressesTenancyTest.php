<?php

/** Las direcciones, las ventas y las opciones de conexión de una tienda (0.84.0) no salen de su negocio. */

use App\Domain\Commerce\Models\Order;
use App\Domain\Sites\Models\SiteAddress;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->useIngestInfrastructure();
    Http::fake(['*/wp-json/*' => Http::response(['ok' => true, 'data' => []]), 'https://*' => Http::response('', 404)]);
    $this->ownerA = $this->userWith2fa();
    $this->ownerB = $this->userWith2fa();
    $this->a = $this->workspaceFor($this->ownerA, 'Negocio A');
    $this->b = $this->workspaceFor($this->ownerB, 'Negocio B');
    // El mismo dominio y los mismos pedidos en los dos negocios.
    [$this->siteA, $this->secretA] = $this->connectedSite($this->a);
    [$this->siteB, $this->secretB] = $this->connectedSite($this->b);
    foreach ([[$this->siteA, $this->secretA], [$this->siteB, $this->secretB]] as [$site, $secret]) {
        $this->withHeader('User-Agent', 'ImaginaGrowthConnector/0.1.30; https://tienda.co')
            ->postSigned($site, $secret, [$this->envelope($site, 'order.paid', ['order' => $this->orderSnapshot()])])->assertStatus(202);
        $this->withHeader('User-Agent', 'ImaginaGrowthConnector/0.1.30; https://staging.tienda.co')
            ->postSigned($site, $secret, [$this->envelope($site, 'order.paid', ['order' => $this->orderSnapshot(['order_id' => '9'])])])->assertJsonPath('address', 'pending');
    }
    $this->runWorker();
});

function addressIn($test, string $key): SiteAddress
{
    return app(CurrentWorkspace::class)->run($test->{$key}, fn () => SiteAddress::query()->firstOrFail());
}

it('no se responde por la tienda de otro negocio', function () {
    $foreign = addressIn($this, 'b')->publicId();
    $base = "/api/w/{$this->a->publicId()}/sites";
    $this->actingAs($this->ownerA)->putJson("{$base}/{$this->siteB->publicId()}/addresses/{$foreign}", ['answer' => 'copy'])->assertNotFound();
    $this->putJson("{$base}/{$this->siteA->publicId()}/addresses/{$foreign}", ['answer' => 'copy'])->assertNotFound();
    expect(addressIn($this, 'b')->status)->toBe('pending');

    // Responder en uno no toca lo guardado del otro.
    $this->putJson("{$base}/{$this->siteA->publicId()}/addresses/".addressIn($this, 'a')->publicId(), ['answer' => 'copy'])->assertOk();
    expect(DB::table('site_held_batches')->pluck('workspace_id')->all())->toBe([$this->b->id]);
});

it('las ventas repetidas se buscan solo en el mismo negocio y quitar una tienda no toca las de otro', function () {
    $base = "/api/w/{$this->a->publicId()}/sites";
    $this->actingAs($this->ownerA)->getJson("{$base}/{$this->siteA->publicId()}/sales")->assertOk()->assertJsonPath('sales.orders', 1)->assertJsonPath('sales.repeated', 0);
    $this->getJson("{$base}/{$this->siteB->publicId()}/sales")->assertNotFound();
    $this->deleteJson("{$base}/{$this->siteB->publicId()}", ['sales' => 'all'])->assertNotFound();
    $this->putJson("{$base}/{$this->siteB->publicId()}/sales", ['sales' => 'all'])->assertNotFound();

    $this->deleteJson("{$base}/{$this->siteA->publicId()}", ['sales' => 'all'])->assertOk();
    $paid = fn (string $key) => app(CurrentWorkspace::class)->run($this->{$key}, fn () => Order::query()->where('is_paid', true)->count());
    expect($paid('a'))->toBe(0)->and($paid('b'))->toBe(1);
    $this->getJson("{$base}/removed")->assertOk()->assertJsonCount(1, 'sites');
    $this->actingAs($this->ownerB)->getJson("/api/w/{$this->b->publicId()}/sites/removed")->assertOk()->assertJsonCount(0, 'sites');
});

it('al conectar solo se ofrecen las tiendas del mismo negocio', function () {
    $this->actingAs($this->ownerA)->getJson("/api/w/{$this->a->publicId()}/sites/connect-options?site_url=https://nueva.co")->assertOk()
        ->assertJsonCount(1, 'candidates')->assertJsonPath('candidates.0.id', $this->siteA->publicId());
    $this->postJson("/api/w/{$this->a->publicId()}/sites/connect-codes", ['same_as' => $this->siteB->publicId()])->assertUnprocessable();
    $this->getJson("/api/w/{$this->b->publicId()}/sites/connect-options")->assertNotFound();
});
