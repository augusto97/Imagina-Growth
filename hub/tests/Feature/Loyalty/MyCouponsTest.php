<?php

use App\Domain\Commerce\Jobs\FinishCoupon;
use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Identity\SiteToken;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/LoyaltyFixtures.php';

/*
 * S7 de la auditoría 0.84: el cupón de un canje se veía una sola vez y volver a tocar «Canjear» gastaba los puntos otra vez.
 * Ahora «Mis recompensas» trae los cupones que la persona tiene sin usar, repetir el canje devuelve el mismo, y si la tienda
 * tarda en crearlo aparece después o los puntos vuelven solos.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site, $this->secret] = $this->connectedSite($this->ws);
    $this->store = 'ok';
    Http::fake(['tienda.co/wp-json/*' => fn () => match ($this->store) {
        'ok' => Http::response(['ok' => true, 'data' => ['coupon_id' => '991']]),
        'rejects' => Http::response(['ok' => false, 'error' => ['code' => 'woocommerce_missing', 'message' => 'WooCommerce no está activo']], 409),
        default => throw new ConnectionException('cURL error 28: Operation timed out'),
    }]);
    Queue::fake([FinishCoupon::class]);
    $this->program = loyaltyProgram($this->ws);
    $this->reward = loyaltyReward($this->ws, $this->program);
    $this->postSigned($this->site, $this->secret, [$this->envelope($this->site, 'order.paid', ['order' => $this->orderSnapshot(['order_id' => '300', 'coupons' => []])])]);
    $this->runWorker();
    $this->contact = app(CurrentWorkspace::class)->run($this->ws, fn () => Contact::query()->firstOrFail());
    loyaltyIn($this->ws, fn ($ledger) => $ledger->earnPoints($this->contact->id, 5000, 'campaign', 'bono'));
    $this->token = SiteToken::sign($this->secret, ['ref' => 'wc:77', 'site' => $this->site->publicId(), 'exp' => time() + 86400 * 30]);
});

function myCouponsRedeem($test, ?string $reward = null): TestResponse
{
    return $test->call('POST', "/p/{$test->site->public_key}/me/redeem", [], [], [], ['CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'HTTP_ORIGIN' => 'https://tienda.co'],
        json_encode(['token' => $test->token, 'reward_id' => $reward ?? $test->reward->publicId()]));
}

function myCoupons($test): array
{
    return $test->getJson("/p/{$test->site->public_key}/me?token={$test->token}")->assertOk()->json('coupons');
}

function myPoints($test): int
{
    return loyaltyIn($test->ws, fn ($ledger) => $ledger->pointsBalance($test->contact->id));
}

it('canjear otra vez la misma recompensa devuelve el cupón que tiene sin usar, sin gastar más puntos', function () {
    $first = myCouponsRedeem($this)->assertOk();
    $again = myCouponsRedeem($this)->assertOk();
    expect($again->json('coupon.code'))->toBe($first->json('coupon.code'))->and($again->json('balance'))->toBe(4500)->and($first->json('again'))->toBeFalse()
        ->and($again->json('again'))->toBeTrue()->and(myPoints($this))->toBe(4500);

    // Cuando lo usa, puede canjear otro.
    app(CurrentWorkspace::class)->run($this->ws, fn () => CouponIssued::query()->update(['status' => 'redeemed']));
    $next = myCouponsRedeem($this)->assertOk();
    expect($next->json('coupon.code'))->not->toBe($first->json('coupon.code'))->and($next->json('balance'))->toBe(4000);
});

it('«Mis recompensas» trae los cupones de la persona que todavía sirven en esa tienda, primero el que vence antes', function () {
    myCouponsRedeem($this)->assertOk();
    [$other] = $this->connectedSite($this->ws, 'otra.co');
    app(CurrentWorkspace::class)->run($this->ws, function () use ($other) {
        $stranger = Contact::query()->create(['workspace_id' => $this->ws->id]);
        $coupon = fn (string $code, array $attrs = []) => CouponIssued::query()->create($attrs + ['workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'code' => $code, 'contact_id' => $this->contact->id,
            'source_type' => 'widget', 'kind' => 'percent', 'amount' => '10.00', 'rules' => ['minimum_amount' => '50000.00'], 'status' => 'active', 'expires_at' => now()->addDays(3)]);
        $coupon('HOLA-1');
        $coupon('CUMPLE-1', ['source_type' => 'flow', 'kind' => 'free_shipping', 'amount' => '0.00', 'rules' => null, 'expires_at' => now()->addDays(2)]);
        $coupon('USADO', ['status' => 'redeemed']);
        $coupon('VENCIDO', ['expires_at' => now()->subHour()]);
        $coupon('FALLO', ['status' => 'failed']);
        $coupon('SALDO-1', ['source_type' => 'wallet']);
        $coupon('CREADOR', ['source_type' => 'affiliate']);
        $coupon('AJENO', ['contact_id' => $stranger->id]);
        $coupon('OTRA', ['site_id' => $other->id]);
        // Solo para la primera compra, y esta persona ya compró: la tienda se lo rechazaría.
        $coupon('PRIMERA', ['rules' => ['first_purchase_only' => true]]);
        Order::query()->update(['is_paid' => true]);
    });
    $mine = myCoupons($this);
    expect(array_column($mine, 'code'))->toMatchArray(['CUMPLE-1', 'HOLA-1'])->toHaveCount(3)
        ->and($mine[0])->toMatchArray(['description' => 'Envío gratis', 'status' => 'ready', 'reward_id' => null])
        ->and($mine[1]['description'])->toBe('10% de descuento en compras desde $50.000')->and($mine[1]['expires_at'])->toMatch('/^\d{4}-\d{2}-\d{2}$/')
        ->and($mine[2])->toMatchArray(['description' => '$20.000 de descuento', 'reward_id' => $this->reward->publicId()])->and($mine[2]['id'])->toStartWith('cpn_');
});

it('si la tienda tarda, el canje queda en camino y aparece cuando la tienda lo crea', function () {
    $this->store = 'slow';
    $res = myCouponsRedeem($this)->assertOk();
    expect($res->json('balance'))->toBe(4500)->and($res->json())->not->toHaveKey('coupon')
        ->and($res->json('message'))->toBe('Estamos creando tu cupón. En unos minutos lo ves en «Tus cupones». Si no se puede, tus puntos vuelven solos.');
    $pending = myCoupons($this);
    expect($pending)->toHaveCount(1)->and($pending[0])->toMatchArray(['id' => $res->json('pending.coupon'), 'code' => null, 'status' => 'pending', 'description' => '$20.000 de descuento']);

    // Volver a tocar no gasta más puntos.
    expect(myCouponsRedeem($this)->assertOk()->json('pending.coupon'))->toBe($res->json('pending.coupon'))->and(myPoints($this))->toBe(4500);
    Queue::assertPushed(FinishCoupon::class, 1);

    $this->store = 'ok';
    $this->travel(1)->minutes();
    app(CurrentWorkspace::class)->run($this->ws, fn () => app()->call([Queue::pushed(FinishCoupon::class)->last(), 'handle']));
    $ready = myCoupons($this);
    expect($ready[0]['status'])->toBe('ready')->and($ready[0]['code'])->toStartWith('PUNTOS-')->and(myPoints($this))->toBe(4500);
    $rows = $this->chRows($this->ws, "SELECT JSONExtractString(toJSONString(properties), 'coupon_code') AS c FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'points.redeemed'");
    expect($rows)->toBe([['c' => $ready[0]['code']]]);
});

it('si en un día no se pudo crear, los puntos vuelven solos; si la tienda dice que no, en el momento', function () {
    $this->store = 'slow';
    myCouponsRedeem($this)->assertOk();
    $this->travel(25)->hours();
    app(CurrentWorkspace::class)->run($this->ws, fn () => app()->call([Queue::pushed(FinishCoupon::class)->last(), 'handle']));
    expect(myPoints($this))->toBe(5000)->and(myCoupons($this))->toBe([]);

    $this->store = 'rejects';
    $this->travel(6)->minutes();
    myCouponsRedeem($this)->assertStatus(422)->assertJsonPath('error.message', 'No pudimos crear tu cupón ahora. Tus puntos no se descontaron; intenta de nuevo.');
    expect(myPoints($this))->toBe(5000);
});
