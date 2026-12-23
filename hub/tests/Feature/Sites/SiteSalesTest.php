<?php

/**
 * Las ventas de una tienda que se quitó (0.84.0, S36 y S37 de la auditoría): quien cambió de dominio antes de esta versión
 * quedó con dos tiendas y sus ventas dobles. Al eliminar una tienda se pregunta si sus ventas siguen contando, y se puede
 * corregir después.
 */

use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->useIngestInfrastructure();
    Http::fake(['*/wp-json/*' => Http::response(['ok' => true, 'data' => []]), 'https://*' => Http::response('', 404)]);
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->old, $this->oldSecret] = $this->connectedSite($this->ws, 'vieja.co');
    [$this->new, $this->newSecret] = $this->connectedSite($this->ws, 'nueva.co');
    $this->url = "/api/w/{$this->ws->publicId()}/sites";
    // La tienda vieja tiene tres pedidos; dos se importaron otra vez desde la nueva, que ya vendió uno más.
    $send = function (Site $site, string $secret, array $ids): void {
        $this->postSigned($site, $secret, array_map(fn (string $id) => $this->envelope($site, 'order.paid', ['order' => $this->orderSnapshot(['order_id' => $id, 'number' => $id])]), $ids))->assertStatus(202);
    };
    $send($this->old, $this->oldSecret, ['1', '2', '3']);
    $send($this->new, $this->newSecret, ['2', '3', '4']);
    $this->runWorker();
});

function salesIn($test, callable $fn): mixed
{
    return app(CurrentWorkspace::class)->run($test->ws, $fn);
}

/** Lo que suman las ventas del negocio, como lo leen los tableros. */
function salesTotal($test): array
{
    return salesIn($test, fn () => [Order::query()->where('is_paid', true)->count(), (string) Order::query()->where('is_paid', true)->sum('total_ws')]);
}

it('al eliminar dice cuántos pedidos tiene y cuántos están repetidos en otra tienda', function () {
    expect(salesTotal($this))->toBe([6, '1692000.00']);
    $this->actingAs($this->owner)->getJson("{$this->url}/{$this->old->publicId()}/sales")->assertOk()
        ->assertJsonPath('sales.orders', 3)->assertJsonPath('sales.repeated', 2)->assertJsonPath('sales.repeated_in', 'nueva.co')->assertJsonPath('sales.excluded', null);
});

it('sin decir nada, sus ventas siguen contando como siempre', function () {
    $this->actingAs($this->owner)->deleteJson("{$this->url}/{$this->old->publicId()}")->assertOk();
    expect(salesTotal($this))->toBe([6, '1692000.00']);
});

it('dejar de contar solo los repetidos no pierde ninguna venta ni lo que vendieron tus mensajes', function () {
    salesIn($this, fn () => Order::query()->where('site_id', $this->old->id)->where('external_id', '2')->update(['attributed_campaign_id' => str_repeat('C', 26), 'channel_last' => 'whatsapp']));
    $before = salesIn($this, fn () => Order::query()->where('site_id', $this->old->id)->where('external_id', '2')->value('updated_at'));

    $this->actingAs($this->owner)->deleteJson("{$this->url}/{$this->old->publicId()}", ['sales' => 'repeated'])->assertOk();

    expect(salesTotal($this))->toBe([4, '1128000.00']);
    salesIn($this, function () use ($before) {
        $gone = Order::query()->where('site_id', $this->old->id)->where('external_id', '2')->firstOrFail();
        expect($gone->status)->toBe('trash')->and((bool) $gone->is_paid)->toBeFalse()->and((string) $gone->updated_at)->toBe((string) $before);
        $twin = Order::query()->where('site_id', $this->new->id)->where('external_id', '2')->firstOrFail();
        expect($twin->getAttribute('attributed_campaign_id'))->toBe(str_repeat('C', 26))->and($twin->getAttribute('channel_last'))->toBe('whatsapp');
        // Las cifras del cliente también.
        expect((int) Contact::query()->firstOrFail()->getAttribute('orders_count'))->toBe(4);
    });
    $this->getJson('/api/w/'.$this->ws->publicId().'/audit-logs')->assertJsonFragment(['label' => 'Dejó de contar ventas de una tienda que quitó']);
});

it('una tienda de prueba puede dejar de contar completa, y se corrige desde la lista de las que quitaste', function () {
    $this->actingAs($this->owner)->deleteJson("{$this->url}/{$this->old->publicId()}", ['sales' => 'all'])->assertOk();
    expect(salesTotal($this))->toBe([3, '846000.00']);

    $this->getJson("{$this->url}/removed")->assertOk()->assertJsonCount(1, 'sites')
        ->assertJsonPath('sites.0.id', $this->old->publicId())->assertJsonPath('sites.0.sales.orders', 3)
        ->assertJsonPath('sites.0.sales.excluded', 'all')->assertJsonPath('sites.0.sales.excluded_orders', 3);

    $this->putJson("{$this->url}/{$this->old->publicId()}/sales", ['sales' => 'repeated'])->assertOk()->assertJsonPath('sales.excluded', 'repeated');
    expect(salesTotal($this))->toBe([4, '1128000.00']);
    $this->putJson("{$this->url}/{$this->old->publicId()}/sales", ['sales' => 'keep'])->assertOk()->assertJsonPath('sales.excluded', null);
    expect(salesTotal($this))->toBe([6, '1692000.00'])
        ->and(DB::table('orders')->whereNotNull('excluded_status')->count())->toBe(0)
        ->and(DB::table('orders')->where('status', 'processing')->count())->toBe(6);
});

it('una tienda conectada no deja de contar: primero se elimina', function () {
    $this->actingAs($this->owner)->putJson("{$this->url}/{$this->old->publicId()}/sales", ['sales' => 'all'])->assertUnprocessable();
    expect(salesTotal($this)[0])->toBe(6);
});

it('si se vuelve a conectar, sus ventas vuelven a contar', function () {
    $this->actingAs($this->owner)->deleteJson("{$this->url}/{$this->old->publicId()}", ['sales' => 'all'])->assertOk();
    $code = $this->postJson("{$this->url}/connect-codes", [])->json('code');
    $this->postJson('/api/connect/exchange', ['code' => $code, 'site_url' => 'https://vieja.co', 'rest_url' => 'https://vieja.co/wp-json/imagina-growth/v1/', 'platform' => 'woocommerce'])->assertOk();
    expect(salesTotal($this))->toBe([6, '1692000.00'])->and($this->old->fresh()->getAttribute('sales_excluded'))->toBeNull();
});

it('un pedido con otro valor o de otra fecha no es el mismo', function () {
    salesIn($this, fn () => Order::query()->where('site_id', $this->new->id)->where('external_id', '2')->update(['total' => '1.00']));
    salesIn($this, fn () => Order::query()->where('site_id', $this->new->id)->where('external_id', '3')->update(['created_at' => '2026-01-01 00:00:00']));
    $this->actingAs($this->owner)->getJson("{$this->url}/{$this->old->publicId()}/sales")->assertJsonPath('sales.repeated', 0)->assertJsonPath('sales.repeated_in', null);
});

it('solo quien administra los sitios decide qué cuenta', function () {
    $this->actingAs($this->owner)->deleteJson("{$this->url}/{$this->old->publicId()}")->assertOk();
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Marketing));
    $this->putJson("{$this->url}/{$this->old->publicId()}/sales", ['sales' => 'all'])->assertForbidden();
    $this->deleteJson("{$this->url}/{$this->new->publicId()}", ['sales' => 'all'])->assertForbidden();
    expect(salesTotal($this)[0])->toBe(6);
});
