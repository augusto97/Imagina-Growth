<?php

use App\Domain\Agency\Models\AgencyClientPrice;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\ExchangeRates;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Agency\AgencyWorld;

/*
 * Cuánto gana la agencia con cada cliente (0.94.0, docs/diseno/para-la-agencia.md §5): lo que entra en el mes por moneda, lo que cuesta su plan
 * repartido entre los clientes y lo que queda. Un cambio de precio vale desde su fecha: el mes pasado no cambia.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    $this->w = AgencyWorld::make($this);
    $this->own = agearClient($this, 'Imagina La Web', ['created_at' => '2024-01-10 12:00:00'], $this->w->owner);
    foreach ([$this->w->a, $this->w->b] as $i => $ws) {
        $ws->forceFill(['created_at' => '2025-0'.($i + 2).'-10 12:00:00'])->save();
    }
    DB::table('accounts')->where('id', $this->w->agency->id)->update(['plan_id' => 'agencias', 'country' => 'CO']); // $ 390.000 con 3 clientes; cada uno de más, $ 99.000
    ExchangeRates::store('2026-12-10', ['COP' => 4000.0, 'MXN' => 20.0], 'prueba');
});

/** Un negocio más en la cuenta de la agencia. @param array<string, mixed> $attrs */
function agearClient(object $t, string $name, array $attrs = [], mixed $owner = null): Workspace
{
    $ws = $t->workspaceFor($owner ?? $t->userWith2fa(), $name);
    $old = $ws->account_id;
    $ws->forceFill($attrs + ['account_id' => $t->w->agency->id, 'created_at' => '2025-06-10 12:00:00'])->save();
    DB::table('accounts')->where('id', $old)->delete();

    return $ws->refresh();
}

/** @param array<string, mixed> $terms */
function agearPrice(object $t, Workspace $client, int|string $amount, array $terms = []): TestResponse
{
    return $t->actingAs($t->w->owner)->putJson($t->w->api($t->own, 'agency/clients/'.$client->publicId().'/price'), $terms + ['amount' => $amount, 'currency' => 'COP', 'every' => 'month', 'day' => 5]);
}

/** @return array<string, mixed> lo que ve el dueño de la agencia */
function agearSee(object $t): array
{
    return $t->actingAs($t->w->owner)->getJson($t->w->api($t->own, 'agency/earnings'))->assertOk()->json('accounts.0');
}

/** @return array<string, string> moneda => valor */
function agearByCurrency(array $rows): array
{
    return array_column($rows, 'amount', 'currency');
}

/** @return array<string, mixed> */
function agearRow(array $data, string $name): array
{
    return collect($data['clients'])->firstWhere('name', $name);
}

function agearAt(object $t, string $local): void
{
    $t->travelTo(CarbonImmutable::parse($local, 'America/Bogota'));
}

it('dice lo que entra en el mes, lo que cuesta el plan repartido y lo que queda', function () {
    agearPrice($this, $this->w->a, 400000)->assertOk();
    agearPrice($this, $this->w->b, 1200000, ['every' => 'quarter', 'day' => 15, 'month' => 2])->assertOk();

    $data = agearSee($this);
    expect($data['month'])->toBe('2026-12')->and($data['currency'])->toBe('COP')
        ->and($data['income'])->toBe([['currency' => 'COP', 'amount' => '800000.00', 'clients' => 2]])
        ->and($data['cost'])->toMatchArray(['currency' => 'COP', 'plan' => '390000.00', 'ai' => '0.00', 'total' => '390000.00', 'clients' => 2])
        ->and($data['left'])->toBe([['currency' => 'COP', 'amount' => '410000.00']])
        ->and($data['total'])->toBeNull()->and($data['missing'])->toBe(0)->and($data['last_month'])->toBe([]);
    $a = agearRow($data, 'Pinturas La 14');
    expect($a['state'])->toBe('priced')->and($a['price'])->toMatchArray(['amount' => '400000.00', 'currency' => 'COP', 'every' => 'month', 'day' => 5, 'monthly' => '400000.00', 'next_charge' => '2027-01-05'])
        ->and($a['cost'])->toMatchArray(['currency' => 'COP', 'total' => '195000.00'])->and($a['left'])->toMatchArray(['currency' => 'COP', 'amount' => '205000.00', 'fx' => null]);
    expect(agearRow($data, 'Café Sierra')['price'])->toMatchArray(['monthly' => '400000.00', 'next_charge' => '2027-02-15']);
    // El negocio propio de la agencia no es un cliente.
    expect(array_column($data['clients'], 'name'))->toBe(['Pinturas La 14', 'Café Sierra'])->and($data['own'])->toBe($this->own->publicId());
});

it('clientes en tres monedas, uno anual, uno sin precio y dos que se fueron a mitad de mes', function () {
    $dental = agearClient($this, 'Consultorio Norte', ['currency' => 'MXN']);
    agearClient($this, 'Taller Ruta 40');
    $before = agearClient($this, 'Se fue después de pagar');
    $after = agearClient($this, 'Se fue antes de pagar');
    agearPrice($this, $this->w->a, 400000);
    agearPrice($this, $this->w->b, 1200, ['currency' => 'USD', 'every' => 'year', 'month' => 3, 'day' => 1]);
    agearPrice($this, $dental, 3000, ['currency' => 'MXN', 'day' => 31]);
    agearPrice($this, $before, 200000, ['day' => 5]);
    agearPrice($this, $after, 300000, ['day' => 20]);
    foreach ([$before, $after] as $ws) {
        $ws->forceFill(['status' => 'closed', 'closed_at' => CarbonImmutable::parse('2026-12-08 15:00:00', 'America/Bogota')->utc()])->save();
    }

    $data = agearSee($this);
    // Cuenta quien seguía el día de su cobro: el que se fue el 8 y se cobraba el 5, sí; el del 20, no.
    expect(agearByCurrency($data['income']))->toBe(['COP' => '600000.00', 'USD' => '100.00', 'MXN' => '3000.00'])
        ->and($data['gone'])->toBe([['name' => 'Se fue después de pagar', 'on' => '2026-12-08', 'why' => 'left', 'amount' => '200000.00', 'currency' => 'COP', 'charge_on' => '2026-12-05']])
        ->and($data['missing'])->toBe(1);
    // Cuatro abiertos: los tres del plan y uno más.
    expect($data['cost'])->toMatchArray(['currency' => 'COP', 'total' => '489000.00', 'clients' => 4])
        ->and(agearByCurrency($data['left']))->toBe(['COP' => '111000.00', 'USD' => '100.00', 'MXN' => '3000.00']);
    // El total, pasado a la moneda de la agencia y con su nota: nunca pesos sumados con dólares.
    expect($data['total'])->toMatchArray(['currency' => 'COP', 'income' => '1600000.00', 'cost' => '489000.00', 'left' => '1111000.00'])
        ->and($data['total']['fx']['fx']['rate'])->toEqual(4000)
        // Para ver lo que queda mientras se escribe el precio: cuánto es un peso del plan en la moneda de cada cliente.
        ->and($data['rates'])->toEqual(['COP' => 1, 'MXN' => 0.005, 'USD' => 0.00025]);
    expect(agearRow($data, 'Taller Ruta 40'))->toMatchArray(['state' => 'none', 'price' => null, 'left' => null, 'counts' => false]);
    $usd = agearRow($data, 'Café Sierra');
    expect($usd['cost'])->toMatchArray(['currency' => 'COP', 'total' => '122250.00'])
        ->and($usd['left'])->toMatchArray(['currency' => 'USD', 'amount' => '69.44'])->and($usd['left']['fx'])->not->toBeNull(); // 100 − 122.250 ÷ 4.000

    // El mes siguiente ya no cuentan los que se fueron.
    agearAt($this, '2027-01-10 10:00:00');
    $data = agearSee($this);
    expect(agearByCurrency($data['income']))->toBe(['COP' => '400000.00', 'USD' => '100.00', 'MXN' => '3000.00'])->and($data['gone'])->toBe([])
        ->and(agearByCurrency($data['last_month']))->toBe(['COP' => '600000.00', 'USD' => '100.00', 'MXN' => '3000.00']);
});

it('sin tasa de cambio no inventa un total: queda por moneda', function () {
    DB::table('fx_rates')->delete();
    app(ExchangeRates::class)->forget();
    agearPrice($this, $this->w->a, 400000);
    agearPrice($this, $this->w->b, 300, ['currency' => 'USD']);

    $data = agearSee($this);
    expect($data['total'])->toBeNull()->and($data['rates'])->toEqual(['COP' => 1])->and(agearByCurrency($data['left']))->toBe(['COP' => '10000.00', 'USD' => '300.00'])
        ->and(agearRow($data, 'Café Sierra')['left'])->toBeNull();
});

it('un cambio de precio vale desde su fecha y el mes pasado no cambia', function () {
    agearAt($this, '2026-11-03 10:00:00');
    agearPrice($this, $this->w->a, 400000);
    agearAt($this, '2026-12-10 10:00:00');
    agearPrice($this, $this->w->a, 500000)->assertOk();

    // El cobro del 5 de diciembre ya pasó con el precio de antes.
    $data = agearSee($this);
    expect($data['income'][0]['amount'])->toBe('400000.00')->and($data['last_month'][0]['amount'])->toBe('400000.00')
        ->and(agearRow($data, 'Pinturas La 14')['price'])->toMatchArray(['amount' => '500000.00', 'from' => '2026-12-10'])
        ->and(agearRow($data, 'Pinturas La 14')['counted'])->toBe(['amount' => '400000.00', 'currency' => 'COP', 'every' => 'month']);

    // «Cambiar también el de este mes»: diciembre sí, noviembre nunca.
    agearPrice($this, $this->w->a, 520000, ['this_month' => true])->assertOk();
    $data = agearSee($this);
    expect($data['income'][0]['amount'])->toBe('520000.00')->and($data['last_month'][0]['amount'])->toBe('400000.00');

    agearAt($this, '2027-01-10 10:00:00');
    $data = agearSee($this);
    expect($data['income'][0]['amount'])->toBe('520000.00')->and($data['last_month'][0]['amount'])->toBe('520000.00');
});

it('un cambio con el cobro todavía por llegar cuenta desde este mes', function () {
    agearAt($this, '2026-11-03 10:00:00');
    agearPrice($this, $this->w->a, 400000, ['day' => 20]);
    agearAt($this, '2026-12-10 10:00:00');
    agearPrice($this, $this->w->a, 500000, ['day' => 20]);

    $data = agearSee($this);
    expect($data['income'][0]['amount'])->toBe('500000.00')->and($data['last_month'][0]['amount'])->toBe('400000.00');
});

it('corregirlo el mismo día no deja un cambio', function () {
    agearAt($this, '2026-11-03 10:00:00');
    agearPrice($this, $this->w->a, 40000);
    agearPrice($this, $this->w->a, 400000);
    expect(AgencyClientPrice::query()->where('client_id', $this->w->a->id)->count())->toBe(1)->and(agearRow(agearSee($this), 'Pinturas La 14')['price']['saved_today'])->toBeTrue();
    // Volver a guardar lo mismo tampoco.
    agearAt($this, '2026-12-10 10:00:00');
    expect(agearRow(agearSee($this), 'Pinturas La 14')['price']['saved_today'])->toBeFalse();
    agearPrice($this, $this->w->a, 400000);
    expect(AgencyClientPrice::query()->where('client_id', $this->w->a->id)->count())->toBe(1);
    expect(agearSee($this)['last_month'][0]['amount'])->toBe('400000.00');
});

it('mover el día de cobro a mitad de mes no lo cuenta dos veces ni lo pierde', function (int $from, int $to) {
    agearAt($this, '2026-11-03 10:00:00');
    agearPrice($this, $this->w->a, 400000, ['day' => $from]);
    agearAt($this, '2026-12-10 10:00:00');
    agearPrice($this, $this->w->a, 400000, ['day' => $to]);

    foreach (['2026-12-10 10:00:00', '2027-01-10 10:00:00'] as $when) {
        agearAt($this, $when);
        $data = agearSee($this);
        expect($data['income'][0]['amount'])->toBe('400000.00')->and($data['last_month'][0]['amount'])->toBe('400000.00');
    }
})->with([[5, 20], [20, 5]]);

it('un cliente en pausa deja de contar desde esa fecha y se puede reanudar', function () {
    agearAt($this, '2026-11-03 10:00:00');
    agearPrice($this, $this->w->a, 400000, ['day' => 5]);
    agearPrice($this, $this->w->b, 300000, ['day' => 20]);
    agearAt($this, '2026-12-10 10:00:00');
    foreach ([$this->w->a, $this->w->b] as $ws) {
        $this->actingAs($this->w->owner)->deleteJson($this->w->api($this->own, 'agency/clients/'.$ws->publicId().'/price'))->assertOk();
    }

    $data = agearSee($this);
    expect($data['income'])->toBe([['currency' => 'COP', 'amount' => '400000.00', 'clients' => 1]])
        ->and($data['gone'][0])->toMatchArray(['name' => 'Pinturas La 14', 'why' => 'paused', 'on' => '2026-12-10'])
        ->and($data['missing'])->toBe(0);
    $a = agearRow($data, 'Pinturas La 14');
    expect($a['state'])->toBe('paused')->and($a['price'])->toMatchArray(['amount' => '400000.00', 'until' => '2026-12-10', 'next_charge' => null])->and($a['left'])->toBeNull()
        ->and($a['cost']['total'])->toBe('195000.00'); // su negocio sigue abierto: el plan lo cobra

    agearAt($this, '2027-01-10 10:00:00');
    expect(agearSee($this)['income'])->toBe([]);
    agearPrice($this, $this->w->a, 400000, ['day' => 20])->assertOk();
    expect(agearSee($this)['income'][0]['amount'])->toBe('400000.00')->and(agearSee($this)['last_month'][0]['amount'])->toBe('400000.00');
});

it('quitar un precio que se acaba de poner no deja rastro', function () {
    agearPrice($this, $this->w->a, 400000);
    $this->actingAs($this->w->owner)->deleteJson($this->w->api($this->own, 'agency/clients/'.$this->w->a->publicId().'/price'))->assertOk();

    $data = agearSee($this);
    expect($data['income'])->toBe([])->and($data['missing'])->toBe(2)->and(agearRow($data, 'Pinturas La 14')['state'])->toBe('none')->and($data['gone'])->toBe([]);
});

it('un cliente que llegó este mes cuenta desde este mes', function () {
    $new = agearClient($this, 'Recién llegado', ['created_at' => '2026-12-09 15:00:00']);
    agearPrice($this, $new, 250000, ['day' => 2]);

    $data = agearSee($this);
    expect($data['income'][0]['amount'])->toBe('250000.00')->and($data['last_month'])->toBe([])->and($data['due'])->toBe([])
        ->and(agearRow($data, 'Recién llegado')['price']['next_charge'])->toBe('2027-01-02');
});

it('«no le cobro» es un precio: no queda como si faltara', function () {
    agearPrice($this, $this->w->a, 0)->assertOk();
    $data = agearSee($this);
    expect($data['missing'])->toBe(1)->and(agearRow($data, 'Pinturas La 14'))->toMatchArray(['state' => 'priced'])
        ->and(agearRow($data, 'Pinturas La 14')['left']['amount'])->toBe('-195000.00')->and($data['income'])->toBe([])->and($data['due'])->toBe([]);
});

it('la parte de cada cliente suma el plan completo', function () {
    foreach (range(1, 5) as $i) {
        agearClient($this, "Cliente {$i}");
    }
    $data = agearSee($this);
    $parts = array_map(fn (array $c): string => $c['cost']['total'], $data['clients']);
    expect($parts)->toHaveCount(7)->and(array_sum(array_map('floatval', $parts)))->toEqualWithDelta(786000.0, 0.001)->and($data['cost']['total'])->toBe('786000.00'); // 390.000 + 4 × 99.000
});

it('si la plataforma le puso otro precio a la agencia, el costo es ese', function () {
    BillingSubscription::query()->create(['account_id' => $this->w->agency->id, 'workspace_id' => $this->own->id, 'provider' => 'mercadopago', 'external_id' => 'sub_1', 'status' => 'active',
        'plan_id' => 'agencias', 'cycle' => 'monthly', 'months' => 1, 'currency' => 'COP', 'amount' => '300000.00', 'businesses' => 3, 'extras' => 0, 'lines' => [], 'activated_at' => now()]);
    expect(agearSee($this)['cost'])->toMatchArray(['currency' => 'COP', 'total' => '300000.00']);

    // Los clientes que se abrieron después de suscribirse van aparte.
    foreach (range(1, 2) as $i) {
        agearClient($this, "Nuevo {$i}");
    }
    expect(agearSee($this)['cost'])->toMatchArray(['total' => '399000.00', 'clients' => 4]);
});

it('suma lo que gastó cada cliente en IA el mes pasado, que la plataforma le cobra a la agencia', function () {
    foreach ([[$this->w->a, '2026-11-12', 2.5, 'platform'], [$this->w->a, '2026-11-20', 9, 'own'], [$this->w->a, '2026-12-02', 9, 'platform'], [$this->own, '2026-11-02', 9, 'platform']] as [$ws, $date, $usd, $source]) {
        DB::table('ai_usage')->insert(['workspace_id' => $ws->id, 'date' => $date, 'feature' => 'agent', 'model' => 'm', 'source' => $source, 'requests' => 1, 'cost_usd' => $usd]);
    }
    $data = agearSee($this);
    expect($data['cost'])->toMatchArray(['plan' => '390000.00', 'ai' => '10000.00', 'ai_month' => '2026-11', 'total' => '400000.00'])
        ->and(agearRow($data, 'Pinturas La 14')['cost'])->toMatchArray(['plan' => '195000.00', 'ai' => '10000.00', 'total' => '205000.00'])
        ->and(agearRow($data, 'Café Sierra')['cost'])->toMatchArray(['ai' => '0.00', 'total' => '195000.00']);
});

it('una agencia sin plan de pago no tiene costo', function () {
    DB::table('accounts')->where('id', $this->w->agency->id)->update(['plan_id' => null]);
    agearPrice($this, $this->w->a, 400000);
    $data = agearSee($this);
    expect($data['cost'])->toMatchArray(['total' => '0.00'])->and($data['left'])->toBe([['currency' => 'COP', 'amount' => '400000.00']]);
});

it('revisa lo que se escribe', function () {
    foreach ([['day' => 0], ['day' => 32], ['amount' => -1], ['amount' => '10.555'], ['currency' => 'JPY'], ['every' => 'week'], ['every' => 'year', 'month' => 13]] as $bad) {
        agearPrice($this, $this->w->a, 400000, $bad)->assertStatus(422);
    }
    agearPrice($this, $this->own, 400000)->assertStatus(422)->assertJsonFragment(['message' => 'Es el negocio de tu agencia: el precio va en tus clientes.']);
    $this->w->a->forceFill(['status' => 'closed', 'closed_at' => now()])->save();
    agearPrice($this, $this->w->a, 400000)->assertStatus(422);
    expect(AgencyClientPrice::query()->count())->toBe(0);
});

it('sin decir el mes, el trimestre y el año empiezan en el próximo cobro', function () {
    agearPrice($this, $this->w->a, 900000, ['every' => 'quarter', 'day' => 5]);
    agearPrice($this, $this->w->b, 900000, ['every' => 'year', 'day' => 28]);
    $data = agearSee($this);
    expect(agearRow($data, 'Pinturas La 14')['price'])->toMatchArray(['month' => 1, 'next_charge' => '2027-01-05'])
        ->and(agearRow($data, 'Café Sierra')['price'])->toMatchArray(['month' => 12, 'next_charge' => '2026-12-28']);
});
