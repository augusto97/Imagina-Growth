<?php

use App\Domain\Commerce\Contracts\CouponIssuer;
use App\Domain\Commerce\Data\CouponSpec;
use App\Domain\Commerce\Exceptions\CouponIssueException;
use App\Domain\Commerce\Jobs\FinishCoupon;
use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Sites\Support\SiteLine;
use App\Domain\Sites\Support\SiteLineBusy;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

// S1 de la auditoría 0.84: el cupón se crea dentro de la visita de una persona. Una tienda lenta o caída no puede dejar sin
// atender a las demás: se espera poco, se le llama de a dos y, si viene fallando, se le deja descansar.
beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site] = $this->connectedSite($this->ws);
    $this->asked = [];
    $this->store = fn () => Http::response(['ok' => true, 'data' => ['coupon_id' => '77']]);
    Http::fake(function ($request, $options) {
        if (! str_contains($request->url(), '/wp-json/')) {
            return null;
        }
        $this->asked[] = ['timeout' => $options['timeout'] ?? null] + $request['args'];

        return ($this->store)($request);
    });
    $this->issue = fn (array $spec = []) => app(CurrentWorkspace::class)->run($this->ws, fn () => app(CouponIssuer::class)->issue(new CouponSpec(...$spec + [
        'kind' => 'percent', 'amount' => '10.00', 'sourceType' => 'widget', 'siteId' => $this->site->id, 'description' => 'Widget «Bienvenida»', 'maxSeconds' => SiteLine::VISIT_SECONDS,
    ])));
    $this->coupon = fn () => CouponIssued::withoutWorkspaceScope()->orderByDesc('id')->first();
});

function slowIssue($test, array $spec = []): CouponIssueException
{
    try {
        ($test->issue)($spec);
    } catch (CouponIssueException $e) {
        return $e;
    }
    throw new RuntimeException('El cupón se creó.');
}

it('en la visita de una persona se espera 3 segundos como máximo; en la cola, 10', function () {
    ($this->issue)();
    ($this->issue)(['maxSeconds' => 10]);

    expect(array_column($this->asked, 'timeout'))->toBe([3, 10])->and(($this->coupon)()->status)->toBe('active');
});

it('tras tres fallos seguidos la tienda descansa 5 minutos y después se prueba con una sola orden', function () {
    $this->store = fn () => throw new ConnectionException('cURL error 28: Operation timed out');
    foreach (range(1, 3) as $i) {
        expect(slowIssue($this)->getPrevious())->not->toBeInstanceOf(SiteLineBusy::class);
    }
    $e = slowIssue($this);
    expect($this->asked)->toHaveCount(3)->and($e->getPrevious())->toBeInstanceOf(SiteLineBusy::class)
        ->and($e->getPrevious()->retryAfter)->toBeGreaterThan(290)->and($e->coupon?->status)->toBe('failed');

    // Pasado el descanso, una orden: sigue sin responder y descansa otra vez.
    $this->travel(301)->seconds();
    slowIssue($this);
    slowIssue($this);
    expect($this->asked)->toHaveCount(4);

    // Y cuando responde, todo vuelve a la normalidad.
    $this->travel(301)->seconds();
    $this->store = fn () => Http::response(['ok' => true, 'data' => ['coupon_id' => '78']]);
    ($this->issue)();
    ($this->issue)();
    expect($this->asked)->toHaveCount(6);
});

it('un rechazo del plugin no cuenta como tienda caída', function () {
    $this->store = fn () => Http::response(['ok' => false, 'error' => ['code' => 'woocommerce_missing', 'message' => 'WooCommerce no está activo']], 409);
    foreach (range(1, 5) as $i) {
        slowIssue($this);
    }
    expect($this->asked)->toHaveCount(5);
});

it('como mucho dos órdenes a la vez por tienda, sin frenar a las demás', function () {
    [$other] = $this->connectedSite($this->ws, 'otra.co');
    $inside = [];
    $this->store = function ($request) use (&$inside, $other) {
        if (count($this->asked) === 1) {
            ($this->issue)();   // mientras la primera sigue en curso
        } elseif (count($this->asked) === 2) {
            $inside[] = slowIssue($this)->getPrevious();
            ($this->issue)(['siteId' => $other->id]);
        }

        return Http::response(['ok' => true, 'data' => ['coupon_id' => '1']]);
    };
    ($this->issue)();

    expect($inside)->toHaveCount(1)->and($inside[0])->toBeInstanceOf(SiteLineBusy::class)->and($inside[0]->retryAfter)->toBe(0)
        ->and($this->asked)->toHaveCount(3);
});

it('el cupón que no alcanzó se termina en la cola con su mismo código y sus mismos datos', function () {
    Queue::fake([FinishCoupon::class]);
    $this->store = fn () => throw new ConnectionException('cURL error 28: Operation timed out');
    $coupon = slowIssue($this, ['minimumAmount' => '50000.00', 'firstPurchaseOnly' => true])->coupon;
    app(CurrentWorkspace::class)->run($this->ws, fn () => FinishCoupon::later($coupon));
    expect($coupon->fresh()->status)->toBe('pending');

    // Todavía no responde: espera un rato y vuelve a intentar.
    Queue::assertPushed(FinishCoupon::class, 1);
    $run = fn () => app()->call([Queue::pushed(FinishCoupon::class)->last(), 'handle']);
    app(CurrentWorkspace::class)->run($this->ws, $run);
    expect($coupon->fresh())->status->toBe('pending')->last_error->toContain('timed out');
    Queue::assertPushed(FinishCoupon::class, 2);
    expect(Queue::pushed(FinishCoupon::class)->last()->delay->diffInSeconds(now(), true))->toBeGreaterThan(14)->toBeLessThan(60);

    $this->travel(1)->minutes();
    $this->store = fn () => Http::response(['ok' => true, 'data' => ['coupon_id' => '99']]);
    app(CurrentWorkspace::class)->run($this->ws, $run);
    expect($coupon->fresh())->status->toBe('active')->external_coupon_id->toBe('99')->last_error->toBeNull();
    Queue::assertPushed(FinishCoupon::class, 2);
    expect(collect($this->asked)->map(fn ($a) => collect($a)->except('timeout')->all())->unique())->toHaveCount(1)
        ->and($this->asked[0])->toMatchArray(['code' => $coupon->code, 'minimum_amount' => '50000.00', 'first_purchase_only' => true, 'description' => 'Widget «Bienvenida»']);
});

it('si el primer intento sí lo había creado, el segundo lo da por bueno', function () {
    Queue::fake([FinishCoupon::class]);
    $this->store = fn () => throw new ConnectionException('cURL error 28: Operation timed out');
    $coupon = slowIssue($this)->coupon;
    app(CurrentWorkspace::class)->run($this->ws, fn () => FinishCoupon::later($coupon));
    $this->store = fn () => Http::response(['ok' => false, 'error' => ['code' => 'coupon_exists', 'message' => 'Ya existe un cupón con ese código y otros datos']], 409);
    app(CurrentWorkspace::class)->run($this->ws, fn () => app()->call([Queue::pushed(FinishCoupon::class)->last(), 'handle']));

    expect($coupon->fresh()->status)->toBe('active');
});

it('si la tienda tarda días en volver, la persona tiene los días completos para usarlo; pasados tres, se deja de intentar', function () {
    Queue::fake([FinishCoupon::class]);
    $this->store = fn () => throw new ConnectionException('cURL error 28: Operation timed out');
    [$late, $never] = [slowIssue($this, ['expiresInDays' => 7])->coupon, slowIssue($this)->coupon];
    app(CurrentWorkspace::class)->run($this->ws, fn () => [FinishCoupon::later($late), FinishCoupon::later($never, null, new FinishCoupon($this->ws->id, 'otro'))]);
    [$first, $second] = Queue::pushed(FinishCoupon::class)->all();

    $this->travel(2)->days();
    $this->store = fn () => Http::response(['ok' => true, 'data' => ['coupon_id' => '99']]);
    app(CurrentWorkspace::class)->run($this->ws, fn () => app()->call([$first, 'handle']));
    $until = now('America/Bogota')->addDays(7)->toDateString();
    expect($late->fresh())->status->toBe('active')->and($late->fresh()->expires_at->setTimezone('America/Bogota')->toDateTimeString())->toBe("{$until} 23:59:59")
        ->and(collect($this->asked)->last()['expires_at'])->toBe($until);

    $this->travel(2)->days();
    $asked = count($this->asked);
    app(CurrentWorkspace::class)->run($this->ws, fn () => app()->call([$second, 'handle']));
    expect($never->fresh()->status)->toBe('failed')->and($this->asked)->toHaveCount($asked);
    // Lo que tocaba hacer si no se podía crear (por ejemplo, devolver los puntos).
    Queue::assertPushed(FinishCoupon::class, fn ($job) => $job->couponId === 'otro');
});

it('vence al final del día con la hora de la tienda, también si se crea de noche (0.85.0)', function (string $now, string $timezone, string $date, string $ends) {
    $this->site->forceFill(['timezone' => $timezone])->save();
    $this->travelTo(CarbonImmutable::parse($now));
    $coupon = ($this->issue)(['expiresInDays' => 7]);

    // El hub y la tienda lo dan por vencido en el mismo momento.
    expect($this->asked[0]['expires_at'])->toBe($date)->and($coupon->fresh()->expires_at->utc()->toDateTimeString())->toBe($ends);
})->with([
    'de día en Bogotá' => ['2026-12-23T15:00:00Z', 'America/Bogota', '2026-12-30', '2026-12-31 04:59:59'],
    'de noche en Bogotá: en UTC ya es el 24' => ['2026-12-24T02:08:00Z', 'America/Bogota', '2026-12-30', '2026-12-31 04:59:59'],
    'una tienda con la hora en UTC' => ['2026-12-24T02:08:00Z', 'UTC', '2026-12-31', '2026-12-31 23:59:59'],
]);

it('un intento nuevo poco después de uno fallido usa el mismo código: la tienda no queda con dos', function () {
    $this->store = fn () => throw new ConnectionException('cURL error 28: Operation timed out');
    $contact = app(CurrentWorkspace::class)->run($this->ws, fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'country' => 'CO']));
    $spec = ['sourceType' => 'wallet', 'sourceId' => 'carrito-1', 'contactId' => $contact->id];
    $failed = slowIssue($this, $spec)->coupon;
    $this->store = fn () => Http::response(['ok' => true, 'data' => ['coupon_id' => '5']]);

    expect(($this->issue)($spec)->id)->toBe($failed->id)
        ->and(($this->issue)($spec)->id)->not->toBe($failed->id)          // ese ya se entregó
        ->and(CouponIssued::withoutWorkspaceScope()->count())->toBe(2);
});
