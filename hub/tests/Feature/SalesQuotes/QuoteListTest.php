<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Identity\IdentityResolver;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\SalesQuotes\QuoteAcceptance;
use App\Domain\SalesQuotes\QuoteDesk;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/QuotePanelFixtures.php';

/*
 * Embudo → Cotizaciones y la franja (0.92.0, docs/diseno/venta-en-el-chat.md §2.4): las cifras son la suma de las filas que se ven al tocarlas, cada
 * quien ve las suyas y nada cuesta una consulta por fila.
 */

beforeEach(function () {
    sqtSetup($this);
    sqpReach($this, $this->ana);
});

/** @return array<string, mixed> */
function sqlList($test, string $query = '', $as = null): array
{
    return sqpCall($test, 'GET', $query === '' ? '' : '?'.$query, as: $as)->assertOk()->json();
}

/** Lo que dice una cifra: cuántas son y cuánto suman en pesos. */
function sqlSum(array $sum): array
{
    return [$sum['count'], array_column($sum['amounts'], 'amount', 'currency')['COP'] ?? null];
}

/** Un mes con de todo: cinco mandadas, un borrador, y una que se vence mañana. */
function sqlMonth($test): array
{
    $line = fn (string $price): array => ['lines' => [['name' => 'Trabajo', 'quantity' => '1', 'price' => $price]], 'deposit_type' => 'none', 'deposit' => null];
    $luz = sqpIn($test, fn () => Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => 'Luz', 'last_name' => 'Mora', 'name_prefix_bidx' => IdentityResolver::namePrefixes($test->ws->id, 'Luz Mora')]));
    $q = [
        'waiting' => sqtSent($test, ['title' => 'Cocina'] + $line('1000000')),
        'opened' => sqtSent($test, ['title' => 'Baño'] + $line('2000000'), $luz),
        'tomorrow' => sqtSent($test, ['title' => 'Sala', 'valid_until' => '2027-01-05'] + $line('300000')),
        'yes' => sqtSent($test, ['title' => 'Patio'] + $line('5000000')),
        'no' => sqtSent($test, ['title' => 'Techo'] + $line('700000')),
        'draft' => sqtDraft($test, ['title' => 'Piso'] + $line('90000')),
    ];
    $test->travel(5)->minutes();
    sqtDo($test, function (QuoteDesk $d) use ($q, $test) {
        $d->opened($q['opened']);
        $d->accept($q['yes'], QuoteAcceptance::staff($test->owner->id));
        $d->decline($q['no'], 'staff', 'price', null, $test->owner->id);
    });

    return $q;
}

it('dice cuántas esperan respuesta y por cuánto, lo aceptado en el mes y la que se vence mañana, y cada cifra abre esas filas', function () {
    sqlMonth($this);
    $list = sqlList($this);
    expect(array_column($list['data'], 'title'))->toBe(['Baño', 'Sala', 'Cocina'], 'lo último que pasó va primero')
        ->and(array_map(sqlSum(...), $list['totals']))->toBe([
            'waiting' => [3, '3300000.00'], 'expiring' => [1, '300000.00'], 'sent' => [2, '1300000.00'], 'viewed' => [1, '2000000.00'], 'draft' => [1, '90000.00'],
            'accepted' => [1, '5000000.00'], 'declined' => [1, '700000.00'], 'expired' => [0, null], 'cancelled' => [0, null], 'all' => [6, '9090000.00'],
        ])->and(sqlSum($list['month']))->toBe([1, '5000000.00']);

    foreach ($list['totals'] as $state => $sum) {
        $rows = sqlList($this, 'state='.$state)['data'];
        expect(count($rows))->toBe($sum['count'], $state)->and(number_format(array_sum(array_map('floatval', array_column($rows, 'total'))), 2, '.', ''))->toBe($sum['amounts'][0]['amount'] ?? '0.00', $state);
    }

    // Al día siguiente la de mañana ya venció, sin esperar a la tarea que la marca.
    $this->travelTo('2027-01-06 15:00');
    $list = sqlList($this);
    expect([sqlSum($list['totals']['waiting']), sqlSum($list['totals']['expired']), sqlSum($list['totals']['expiring'])])->toBe([[2, '3000000.00'], [1, '300000.00'], [0, null]])
        ->and(array_column(sqlList($this, 'state=expired')['data'], 'state'))->toBe(['expired']);
});

it('el periodo mira hacia atrás y nunca esconde lo que está por hacer', function () {
    sqlMonth($this);
    $this->travelTo('2027-02-10 15:00');
    $month = sqlList($this);
    expect(array_map(fn (string $s) => $month['totals'][$s]['count'], ['draft', 'accepted', 'declined', 'expired']))->toBe([1, 0, 0, 0])
        ->and(sqlSum($month['month']))->toBe([0, null])->and($month['any'])->toBeTrue();
    $all = sqlList($this, 'period=90&state=all');
    expect(array_map(fn (string $s) => $all['totals'][$s]['count'], ['draft', 'accepted', 'declined', 'expired', 'waiting']))->toBe([1, 1, 1, 3, 0])->and($all['data'])->toHaveCount(6)
        ->and(sqlSum($all['month']))->toBe([0, null], 'lo del mes no cambia con el periodo');
});

it('busca por la persona, el número, el nombre o el valor, y las cifras siguen a lo que se busca', function (string $q, array $titles) {
    sqlMonth($this);
    $list = sqlList($this, 'state=all&q='.urlencode($q));
    expect(collect($list['data'])->pluck('title')->sort()->values()->all())->toBe($titles)->and($list['totals']['all']['count'])->toBe(count($titles));
})->with([['Luz', ['Baño']], ['luz mora', ['Baño']], ['#2', ['Baño']], ['3', ['Sala']], ['coci', ['Cocina']], ['$ 5.000.000', ['Patio']], ['300000', ['Sala']], ['nada', []], ['%', []]]);

it('nunca suma pesos con dólares', function () {
    sqlMonth($this);
    $this->ws->forceFill(['currency' => 'USD'])->save();
    $usd = sqtSent($this, ['title' => 'Afuera', 'lines' => [['name' => 'Trabajo', 'quantity' => '1', 'price' => '99.50']], 'deposit_type' => 'none', 'deposit' => null]);
    $sum = sqlList($this)['totals']['waiting'];
    expect($usd->currency)->toBe('USD')->and($sum)->toBe(['count' => 4, 'amounts' => [['currency' => 'COP', 'amount' => '3300000.00'], ['currency' => 'USD', 'amount' => '99.50']]]);
});

it('quien atiende ve las suyas y las de sus personas; las plantillas no salen', function () {
    $q = sqlMonth($this);
    sqtDraft($this, ['title' => 'La de siempre'], with: ['template' => true]);
    $agent = sqpAgent($this);
    expect(sqlList($this, 'state=all', $agent))->toMatchArray(['data' => [], 'any' => false]);
    $mine = sqpIn($this, fn () => $q['waiting']->forceFill(['owner_id' => $agent->id])->save());
    $list = sqlList($this, 'state=all', $agent);
    expect($mine)->toBeTrue()->and(array_column($list['data'], 'title'))->toBe(['Cocina'])->and(sqlSum($list['totals']['all']))->toBe([1, '1000000.00'])->and($list['people'])->toBe([]);

    // Quien ve todo elige de quién.
    $all = sqlList($this, 'state=all');
    expect(array_column($all['people'], 'name'))->toEqualCanonicalizing([$agent->name, $this->owner->name])->and($all['data'])->toHaveCount(6);
    expect(array_column(sqlList($this, 'state=all&owner='.$agent->publicId())['data'], 'title'))->toBe(['Cocina'])
        ->and(sqlList($this, 'state=all&owner=usr_01ARZ3NDEKTSV4RRFFQ69G5FAV')['data'])->toBe([]);
});

it('treinta filas cuestan las mismas consultas que tres, y sigue en la otra página', function () {
    sqlMonth($this);
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        sqlList($this, 'state=all');
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    };
    $count();
    $few = $count();
    for ($i = 0; $i < 28; $i++) {
        sqtSent($this, ['title' => 'Otra '.$i]);
    }
    $many = $count();
    $page = sqlList($this, 'state=all');
    expect($many)->toBe($few)->and($page['data'])->toHaveCount(30)->and($page['next_page'])->toBe(2)->and(sqlList($this, 'state=all&page=2'))->toMatchArray(['next_page' => null])
        ->and(sqlList($this, 'state=all&page=2')['data'])->toHaveCount(4);
});

it('la franja lleva las que todavía piden algo, la que espera respuesta primero, y el perfil las lleva todas', function () {
    $q = sqlMonth($this);
    $strip = fn ($as = null) => sqpCall($this, 'GET', '/contacts/'.$this->ana->publicId().'/sales-quotes', as: $as)->assertOk()->json();
    expect(array_column($strip()['live'], 'title'))->toBe(['Sala', 'Cocina', 'Piso', 'Patio', 'Techo'])->and($strip()['data'])->toHaveCount(5);
    sqpCall($this, 'GET', '/contacts/'.$this->ana->publicId().'/sales-quotes', as: sqpAgent($this))->assertNotFound();

    // Un mes después: la aceptada que todavía debe sigue ahí; las que ya no se mueven, no.
    $this->travelTo('2027-02-10 15:00');
    expect(array_column($strip()['live'], 'title'))->toBe(['Patio']);
    paidPay($this, sqtCharge($this, $q['yes']));
    expect(array_column($strip()['live'], 'title'))->toBe(['Patio'], 'recién pagada: se ve que ya quedó');
    $this->travelTo('2027-02-26 15:00');
    expect($strip()['live'])->toBe([]);
});

it('dice por qué no se le puede mandar un enlace para pagar', function () {
    sqtSent($this);
    expect(sqlList($this)['data'][0])->toMatchArray(['money' => ['blocked' => null] + sqlList($this)['data'][0]['money']])->and(sqlList($this)['data'][0]['can']['charge'])->toBeTrue();
    sqpIn($this, fn () => PaymentAccount::query()->update(['currency' => 'USD']));
    expect(sqlList($this)['data'][0]['money']['blocked'])->toBe('currency')->and(sqlList($this)['data'][0]['can'])->toMatchArray(['charge' => false, 'pay' => true]);
    sqpIn($this, fn () => PaymentAccount::query()->delete());
    expect(sqlList($this)['data'][0]['money']['blocked'])->toBe('no_account');
});
