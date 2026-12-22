<?php

use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Ingest\Events\EventIngested;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/*
 * Qué pedidos cuentan como venta (0.75.0, eventos.md §5): un pedido pagado que se despacha sigue contando, el dueño elige
 * los estados y los métodos de su tienda, y los pedidos que perdieron la venta la recuperan sin volver a reportarla.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site, $this->secret] = $this->connectedSite($this->ws);
    $this->base = "/api/w/{$this->ws->publicId()}/sites/{$this->site->publicId()}/order-settings";
    Http::fake(['tienda.co/wp-json/imagina-growth/v1/commands' => Http::response(['ok' => true, 'data' => []])]);
});

/** Manda el cambio de estado con su foto, como el plugin. */
function paidOrdersStatus($test, string $id, string $from, string $to, array $order = []): void
{
    $test->minute = ($test->minute ?? 0) + 1;
    $at = CarbonImmutable::parse('2026-11-18T10:00:00-05:00')->addMinutes($test->minute)->toIso8601String();
    $test->postSigned($test->site, $test->secret, [$test->envelope($test->site, 'order.status_changed', ['order_id' => $id, 'from' => $from, 'to' => $to,
        'order' => $test->orderSnapshot(array_replace(['order_id' => $id, 'number' => $id, 'status' => $to, 'modified_at' => $at], $order))], ['occurred_at' => $at])]);
    $test->runWorker();
}

function paidOrdersPay($test, string $id, array $order = []): void
{
    $test->postSigned($test->site, $test->secret, [$test->envelope($test->site, 'order.paid', ['order' => $test->orderSnapshot(array_replace(['order_id' => $id, 'number' => $id], $order))])]);
    $test->runWorker();
}

function paidOrdersOf($test, string $id): Order
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Order::query()->where('external_id', $id)->firstOrFail());
}

it('un pedido pagado que se despacha sigue contando, también en un estado propio de la tienda', function () {
    foreach (['shipped' => '1', 'delivered' => '2', 'en-bodega' => '3', 'on-hold' => '4'] as $status => $id) {
        paidOrdersPay($this, $id);
        paidOrdersStatus($this, $id, 'processing', $status);
        $order = paidOrdersOf($this, $id);
        expect($order->is_paid)->toBeTrue($status)->and($order->status)->toBe($status)
            ->and($order->paid_at?->toIso8601String())->toBe('2026-11-17T23:05:00+00:00');
    }
    $contact = app(CurrentWorkspace::class)->run($this->ws, fn () => Contact::query()->firstOrFail());
    expect($contact->orders_count)->toBe(4)->and((string) $contact->revenue_total_ws)->toBe('1128000.00');

    // Sin foto también (`order.status_changed` de un plugin viejo).
    $this->postSigned($this->site, $this->secret, [$this->envelope($this->site, 'order.status_changed', ['order_id' => '1', 'from' => 'shipped', 'to' => 'entregado-tienda'], ['occurred_at' => '2026-11-19T10:00:00-05:00'])]);
    $this->runWorker();
    expect(paidOrdersOf($this, '1')->is_paid)->toBeTrue()->and(paidOrdersOf($this, '1')->status)->toBe('entregado-tienda');
});

it('cancelado, fallido, reembolsado o de vuelta a pendiente deja de contar', function () {
    foreach (['cancelled', 'failed', 'refunded', 'pending'] as $i => $status) {
        paidOrdersPay($this, "9{$i}");
        paidOrdersStatus($this, "9{$i}", 'processing', $status);
        expect(paidOrdersOf($this, "9{$i}")->is_paid)->toBeFalse($status);
    }
});

it('la contraentrega solo cuenta cuando se cobra, aunque se marque enviada o entregada', function () {
    $cod = ['payment_method' => ['id' => 'cod', 'title' => 'Contra entrega', 'is_offline' => true]];
    foreach (['processing', 'shipped', 'delivered', 'en-bodega'] as $i => $status) {
        paidOrdersStatus($this, "2{$i}", 'pending', $status, $cod);
        expect(paidOrdersOf($this, "2{$i}")->is_paid)->toBeFalse($status);
    }
    paidOrdersStatus($this, '20', 'delivered', 'completed', $cod);
    expect(paidOrdersOf($this, '20')->is_paid)->toBeTrue();
});

it('un pedido importado en un estado propio cuenta si la tienda ya lo tenía pagado', function () {
    $this->postSigned($this->site, $this->secret, [
        $this->envelope($this->site, 'order.created', ['order' => $this->orderSnapshot(['order_id' => '30', 'status' => 'en-bodega'])], ['source' => ['type' => 'import']]),
        $this->envelope($this->site, 'order.created', ['order' => $this->orderSnapshot(['order_id' => '31', 'status' => 'en-bodega', 'paid_at' => null])], ['source' => ['type' => 'import']]),
    ]);
    $this->runWorker();
    expect(paidOrdersOf($this, '30')->is_paid)->toBeTrue()->and(paidOrdersOf($this, '31')->is_paid)->toBeFalse();
});

it('recupera las ventas que se perdieron al despachar, sin reportarlas otra vez, y repetirlo no cambia nada', function () {
    foreach (['40' => 'shipped', '41' => 'en-bodega', '42' => 'cancelled', '43' => 'en-bodega'] as $id => $status) {
        if ($id !== 43) {
            paidOrdersPay($this, (string) $id);
        } else {
            paidOrdersStatus($this, '43', 'pending', 'en-bodega', ['paid_at' => null]);
        }
        // Así los dejaba la versión anterior.
        DB::table('orders')->where('external_id', (string) $id)->update(['status' => $status, 'is_paid' => false, 'paid_at' => null]);
    }
    $contactId = paidOrdersOf($this, '40')->contact_id;
    DB::table('contacts')->where('id', $contactId)->update(['orders_count' => 0, 'revenue_total_ws' => 0]);
    $paidEvents = fn () => (int) $this->chRows($this->ws, "SELECT count() AS n FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'order.paid'")[0]['n'];
    Event::fake([EventIngested::class]);
    $before = $paidEvents();

    $this->artisan('igr:orders:recover-paid', ['--pending' => true])->assertSuccessful()->expectsOutputToContain('2 pedidos vuelven a contar');
    expect(paidOrdersOf($this, '40')->is_paid)->toBeTrue()
        ->and(paidOrdersOf($this, '40')->paid_at)->not->toBeNull()
        ->and(paidOrdersOf($this, '41')->is_paid)->toBeTrue()     // la tienda ya lo había informado pagado
        ->and(paidOrdersOf($this, '42')->is_paid)->toBeFalse()
        ->and(paidOrdersOf($this, '43')->is_paid)->toBeFalse();
    expect(DB::table('contacts')->where('id', $contactId)->value('orders_count'))->toBe(2)
        ->and($paidEvents())->toBe($before);
    // Sin `order.paid` nuevo no hay conversión que mandar a Meta ni a Google.
    Event::assertNotDispatched(EventIngested::class);

    $snapshot = DB::table('orders')->orderBy('id')->get(['id', 'is_paid', 'paid_at', 'updated_at'])->toJson();
    $this->artisan('igr:orders:recover-paid')->assertSuccessful();
    expect(DB::table('orders')->orderBy('id')->get(['id', 'is_paid', 'paid_at', 'updated_at'])->toJson())->toBe($snapshot);

    // Con --pending ya no vuelve a revisarlo.
    DB::table('orders')->where('external_id', '40')->update(['is_paid' => false]);
    $this->artisan('igr:orders:recover-paid', ['--pending' => true])->assertSuccessful();
    expect(paidOrdersOf($this, '40')->is_paid)->toBeFalse();
});

it('ofrece los estados y métodos que de verdad tiene la tienda, y con un plugin viejo los que ya se vieron', function () {
    paidOrdersPay($this, '50', ['status' => 'processing', 'payment_method' => ['id' => 'addi', 'title' => 'Addi', 'is_offline' => false]]);
    $this->actingAs($this->owner)->getJson($this->base)->assertOk()->assertJsonPath('data.from_store', false)
        ->assertJsonFragment(['id' => 'processing', 'name' => 'Procesando'])->assertJsonFragment(['id' => 'addi', 'name' => 'Addi']);

    Site::withoutWorkspaceScope()->whereKey($this->site->id)->update(['capabilities' => json_encode([
        'gateways' => ['cod', 'nequi_manual'], 'order_statuses' => ['pending' => 'Pendiente de pago', 'processing' => 'Procesando', 'completed' => 'Completado', 'cancelled' => 'Cancelado', 'empacado' => 'Empacado'],
        'payment_methods' => ['cod' => 'Pagas al recibir', 'nequi_manual' => 'Nequi'],
    ])]);
    $res = $this->actingAs($this->owner)->getJson($this->base)->assertOk()->assertJsonPath('data.from_store', true);
    expect(array_column($res->json('data.statuses'), 'id'))->toBe(['processing', 'completed', 'empacado'])
        ->and($res->json('data.methods'))->toBe([['id' => 'cod', 'name' => 'Pagas al recibir'], ['id' => 'nequi_manual', 'name' => 'Nequi'], ['id' => 'addi', 'name' => 'Addi']])
        ->and($res->json('data.paid_statuses'))->toBe(['processing', 'completed'])
        ->and($res->json('data.cod_methods'))->toBe(['cod']);
});

it('al cambiar qué cuenta como venta avisa al plugin, revisa los pedidos guardados y queda en la actividad', function () {
    $this->site->forceFill(['capabilities' => ['order_statuses' => ['processing' => 'Procesando', 'completed' => 'Completado', 'empacado' => 'Empacado', 'por-verificar' => 'Por verificar'], 'payment_methods' => ['cod' => 'Contra entrega', 'domicilio' => 'Pago al domiciliario', 'nequi_manual' => 'Nequi']]])->save();
    $manual = ['paid_at' => null, 'payment_method' => ['id' => 'nequi_manual', 'title' => 'Nequi', 'is_offline' => false]];
    paidOrdersStatus($this, '60', 'pending', 'empacado', $manual);
    paidOrdersStatus($this, '61', 'pending', 'processing', ['payment_method' => ['id' => 'domicilio', 'title' => 'Pago al domiciliario', 'is_offline' => false]]);
    paidOrdersStatus($this, '62', 'pending', 'completed', ['payment_method' => ['id' => 'domicilio', 'title' => 'Pago al domiciliario', 'is_offline' => false]]);
    expect(paidOrdersOf($this, '60')->is_paid)->toBeFalse()->and(paidOrdersOf($this, '61')->is_paid)->toBeTrue();

    $body = ['paid_statuses' => ['processing', 'completed', 'empacado'], 'cod_methods' => ['domicilio'], 'cod_paid_statuses' => ['completed'], 'manual_methods' => ['nequi_manual']];
    $this->actingAs($this->owner)->putJson($this->base, $body)->assertOk()
        ->assertJsonPath('data.cod_methods', ['domicilio'])->assertJsonPath('data.manual_methods', ['nequi_manual'])->assertJsonPath('data.paid_statuses', ['processing', 'completed', 'empacado']);
    Http::assertSent(fn ($r) => ($r->data()['command'] ?? null) === 'config.refresh');
    expect(paidOrdersOf($this, '60')->is_paid)->toBeTrue()                            // el estado nuevo cuenta
        ->and(paidOrdersOf($this, '60')->getAttribute('is_offline_payment'))->toBeTrue()
        ->and(paidOrdersOf($this, '61')->is_paid)->toBeFalse()                        // ahora es contraentrega sin cobrar
        ->and(paidOrdersOf($this, '61')->is_cod)->toBeTrue()
        ->and(paidOrdersOf($this, '62')->is_paid)->toBeTrue();
    // Los estados de envío que la tienda no tiene siguen contando por si algún día los usa.
    $this->signedJson('GET', '/v1/s/config', $this->site->fresh(), $this->secret)->assertOk()
        ->assertJsonPath('settings.cod_gateways', ['domicilio'])->assertJsonPath('settings.paid_statuses', ['processing', 'completed', 'empacado', 'shipped', 'partial-shipped', 'in-transit', 'out-for-delivery', 'delivered']);
    expect(DB::table('audit_logs')->where('action', 'site.order_settings_saved')->count())->toBe(1);

    // Quitar un estado: los pedidos que están ahí dejan de contar. Guardar lo mismo no hace nada.
    $this->actingAs($this->owner)->putJson($this->base, ['paid_statuses' => ['processing', 'completed']] + $body)->assertOk();
    expect(paidOrdersOf($this, '60')->is_paid)->toBeFalse();
    $this->actingAs($this->owner)->putJson($this->base, ['paid_statuses' => ['processing', 'completed']] + $body)->assertOk();
    expect(DB::table('audit_logs')->where('action', 'site.order_settings_saved')->count())->toBe(2);
});

it('valida lo que se guarda, exige permiso y no toca la tienda de otro negocio', function () {
    $ok = ['paid_statuses' => ['processing'], 'cod_methods' => [], 'cod_paid_statuses' => [], 'manual_methods' => []];
    $this->actingAs($this->owner)->putJson($this->base, ['paid_statuses' => []] + $ok)->assertUnprocessable()->assertJsonValidationErrors('paid_statuses');
    $this->actingAs($this->owner)->putJson($this->base, ['paid_statuses' => ['cancelled']] + $ok)->assertUnprocessable();
    $this->actingAs($this->owner)->putJson($this->base, ['cod_methods' => ['cod']] + $ok)->assertUnprocessable()->assertJsonValidationErrors('cod_paid_statuses');

    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer, true);
    $this->actingAs($viewer)->putJson($this->base, $ok)->assertForbidden();

    $other = $this->userWith2fa();
    $otherWs = $this->workspaceFor($other);
    $this->actingAs($other)->putJson("/api/w/{$otherWs->publicId()}/sites/{$this->site->publicId()}/order-settings", $ok)->assertNotFound();
});

it('acepta «pago pendiente» con los datos de la cuenta y no los guarda con los eventos', function () {
    $this->postSigned($this->site, $this->secret, [$this->envelope($this->site, 'order.payment_pending', [
        'order_id' => '70', 'payment_method' => 'bacs', 'total' => '282000.00', 'currency' => 'COP', 'pay_url' => 'https://tienda.co/finalizar/order-received/70/?key=wc_order_x',
        'pay_instructions' => 'Bancolombia ahorros 123-456789-00 (Pinturas La 14 SAS)',
        'order' => $this->orderSnapshot(['order_id' => '70', 'status' => 'on-hold', 'paid_at' => null, 'coupon_discounts' => [['code' => 'saldo-aaaa1111', 'amount' => '20000.00']]]),
    ])]);
    $this->runWorker();
    expect(DB::table('ingest_rejections')->count())->toBe(0)->and(paidOrdersOf($this, '70')->coupon_discounts)->toBe(['SALDO-AAAA1111' => '20000.00']);
    $stored = $this->chRows($this->ws, "SELECT properties FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'order.payment_pending'");
    expect($stored)->toHaveCount(1)->and($stored[0]['properties'])->not->toContain('123-456789-00');
});
