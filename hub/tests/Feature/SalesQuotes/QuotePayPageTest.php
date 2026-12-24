<?php

use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\SalesQuotes\QuoteCharge;
use App\Domain\SalesQuotes\QuoteDesk;
use Illuminate\Support\Str;

require_once __DIR__.'/QuotePageFixtures.php';

/*
 * Pagar desde la página del cliente (0.92.0, docs/diseno/venta-en-el-chat.md §2.3): el anticipo, lo que falta o todo, con la pasarela del
 * negocio. Volver de la pasarela no es haber pagado, y la página nunca dice algo que no pasó.
 */

beforeEach(fn () => sqtSetup($this));

/** Aceptada por el cliente en su página. */
function sqpAccepted($test, array $more = [])
{
    $quote = sqtSent($test, $more);
    sqpSign($test, $quote)->assertRedirect(sqpPath($test, $quote, '?listo=si'));

    return sqtNow($test, $quote);
}

/** El último cobro de la cotización. */
function sqpLink($test, $quote): ?PaymentLink
{
    return bookingIn($test->ws, fn () => PaymentLink::query()->where('sales_quote_id', $quote->id)->orderByDesc('id')->first());
}

it('después de aceptar paga el anticipo ahí mismo, y al volver la página dice la verdad', function () {
    $quote = sqpAccepted($this);
    expect(sqpText(sqpOpen($this, $quote)))->toContain('Para empezar $600.000')->toContain('Pagar el anticipo')->toContain('Lo que queda después $600.000');

    $to = (string) sqpPost($this, $quote, 'pagar')->assertStatus(303)->headers->get('Location');
    $link = sqpLink($this, $quote);
    expect($to)->toBe($link->url)->toStartWith('https://www.mercadopago.com.co/')->and($link->amount)->toBe('600000.00')->and($link->created_via)->toBe('quote');
    sqpPost($this, $quote, 'pagar')->assertRedirect($to); // tocar otra vez abre el mismo
    expect($this->mp->created())->toBe(1);

    // Vuelve sin pagar: Mercado Pago dice «null». El botón sigue ahí.
    expect(sqpText(sqpOpen($this, $quote, '?payment_id=null&status=null')))->toContain('Pagar el anticipo')->not->toContain('Todavía no nos llega');
    // Vuelve diciendo que pagó y la pasarela no lo confirma: no se da por pagado.
    expect(sqpText(sqpOpen($this, $quote, '?payment_id=777&status=approved')))->toContain('Todavía no nos llega tu pago')->toContain('no pagues otra vez')->not->toContain('Recibimos');

    // La pasarela sí lo tiene, aunque su aviso no haya llegado: la página pregunta.
    paidPayment($this, $link);
    $this->travel(21)->seconds();
    $text = sqpText(sqpOpen($this, $quote, '?payment_id=9001&status=approved'));
    expect($text)->toContain('Te falta $600.000')->toContain('Pagar lo que falta')->toContain('Tus pagos')->toContain('$600.000 · lunes 4 de enero · PSE')->not->toContain('Todavía no nos llega');
});

it('al pagar todo ya no hay nada por cobrar, aunque toque el botón de una página vieja', function () {
    $quote = sqpAccepted($this);
    sqpPost($this, $quote, 'pagar');
    paidPay($this, sqpLink($this, $quote), '9001');
    sqpPost($this, $quote, 'pagar')->assertRedirect();
    $rest = sqpLink($this, $quote);
    expect($rest->kind)->toBe('payment')->and($rest->amount)->toBe('600000.00');
    paidPay($this, $rest, '9002');

    expect(sqpText(sqpOpen($this, $quote)))->toContain('Pagado $1.200.000')->not->toContain('Pagar ');
    sqpPost($this, $quote, 'pagar')->assertRedirect(sqpPath($this, $quote));
    expect($this->mp->created())->toBe(2);
});

it('lo que pagó en el negocio también sale en sus pagos', function () {
    $quote = sqpAccepted($this);
    bookingIn($this->ws, fn () => app(QuoteCharge::class)->record($quote, '600000', 'cash', 'Recibo 14', $this->owner->id, (string) Str::uuid()));

    expect(sqpText(sqpOpen($this, $quote)))->toContain('$600.000 · lunes 4 de enero · Efectivo')->toContain('Te falta $600.000')->not->toContain('Recibo 14'); // la nota es del equipo
});

it('con el 100 % de anticipo o sin anticipo cobra todo, sin hablar de lo que falta', function (array $deposit) {
    $quote = sqpAccepted($this, $deposit);

    expect(sqpText(sqpOpen($this, $quote)))->toContain('Pagar ')->not->toContain('Lo que queda después');
    sqpPost($this, $quote, 'pagar')->assertStatus(303);
    expect(sqpLink($this, $quote)->amount)->toBe('1200000.00');
})->with([[['deposit_type' => 'percent', 'deposit' => '100']], [['deposit_type' => 'none', 'deposit' => null]]]);

it('un pago que tarda en aprobarse (PSE) lo dice y no deja pagar otra vez', function () {
    $quote = sqpAccepted($this);
    sqpPost($this, $quote, 'pagar');
    paidPay($this, sqpLink($this, $quote), '9001', ['status' => 'in_process', 'date_approved' => null]);

    expect(sqpText(sqpOpen($this, $quote)))->toContain('Tu pago está en camino')->toContain('No pagues otra vez')->not->toContain('Pagar el anticipo');
    sqpPost($this, $quote, 'pagar')->assertRedirect(sqpPath($this, $quote));
    expect($this->mp->created())->toBe(1);
});

it('sin pasarela, o con una de otra moneda, dice cómo pagar con lo que escribió el negocio', function (string $case) {
    sqtSettings($this, ['pay_by_hand' => "Bancolombia ahorros 123-456\nA nombre de Pinturas La 14"]);
    bookingIn($this->ws, fn () => $case === 'sin pasarela' ? PaymentAccount::query()->delete() : PaymentAccount::query()->update(['currency' => 'USD']));
    $quote = sqpAccepted($this);

    expect(sqpText(sqpOpen($this, $quote)))->toContain('Cómo pagar')->toContain('Bancolombia ahorros 123-456')->toContain('Para empezar $600.000')->not->toContain('Pagar el anticipo');
    sqpPost($this, $quote, 'pagar')->assertRedirect(sqpPath($this, $quote));
    expect(sqpLink($this, $quote))->toBeNull();

    sqtSettings($this, ['pay_by_hand' => null]);
    expect(sqpText(sqpOpen($this, $quote)))->toContain('te va a escribir para acordar el pago')->not->toContain('Cómo pagar');
})->with(['sin pasarela', 'otra moneda']);

it('si la pasarela no responde lo dice, muestra otra forma de pagar y le avisa al negocio', function () {
    sqtSettings($this, ['pay_by_hand' => 'Nequi 300 123 4567']);
    $quote = sqpAccepted($this);
    $this->mp->down = true;

    $text = sqpText(sqpPost($this, $quote, 'pagar')->assertStatus(503));
    expect($text)->toContain('No pudimos abrir el pago')->toContain('Nequi 300 123 4567')->toContain('Pagar el anticipo')
        ->and(sqtNotices('connection.alert'))->toHaveCount(1)->and(sqtNotices('quote.pay_failed'))->toHaveCount(1)
        ->and(sqtNotices('quote.pay_failed')[0])->toContain('Ana Ruiz quiso pagar tu cotización y no pudo');
});

it('sin aceptarla no se paga desde la página', function () {
    $quote = sqtSent($this);
    expect(sqpText(sqpOpen($this, $quote)))->toContain('Después puedes pagar el anticipo de $600.000 aquí mismo.')->not->toContain('Se abre Mercado Pago');
    sqpPost($this, $quote, 'pagar')->assertRedirect(sqpPath($this, $quote));
    expect(sqpLink($this, $quote))->toBeNull();
});

it('una de cero pesos se acepta y no habla de pagar', function () {
    $quote = sqpAccepted($this, ['lines' => [['name' => 'Visita técnica', 'quantity' => '1', 'price' => '0']], 'deposit_type' => 'none', 'deposit' => null]);
    expect(sqpText(sqpOpen($this, $quote)))->toContain('Sin costo')->not->toContain('Pagar')->not->toContain('acordar el pago');
});

it('pagó una que el negocio retiró: le dice que lo recibieron y qué sigue, sin decir que quedó aceptada', function () {
    $quote = sqtSent($this);
    $link = sqtCharge($this, $quote, 'inbox');
    sqtDo($this, fn (QuoteDesk $d) => $d->cancel($quote, $this->owner->id));
    paidPay($this, $link);

    $text = sqpText(sqpOpen($this, $quote));
    expect($text)->toContain('Recibimos tu pago de $600.000')->toContain('te va a escribir para contarte qué sigue')->toContain('No tienes que pagar nada más')
        ->not->toContain('aceptada')->not->toContain('la retiró')
        ->and(sqtNotices('quote.paid_anyway'))->toHaveCount(1)->and(sqtNotices('quote.paid_anyway')[0])->toContain('$600.000')->toContain('La habías retirado');
});

it('pagó mientras la cambiaban: ve que su pago cuenta y qué cambió, y la puede aceptar', function () {
    $quote = sqtSent($this);
    sqtDo($this, fn (QuoteDesk $d) => $d->opened($quote));
    $link = sqtCharge($this, $quote, 'inbox');
    sqtChange($this, $quote, ['lines' => [['name' => 'Pintar fachada e interiores', 'quantity' => '1', 'price' => '1400000']]]);
    paidPay($this, $link);

    $text = sqpText(sqpOpen($this, $quote));
    expect($text)->toContain('Recibimos tu pago de $600.000')->toContain('La cotización cambió después')->toContain('$1.400.000')->toContain('Aceptar la cotización')
        ->and(sqtNotices('quote.paid_anyway')[0])->toContain('La cambiaste mientras pagaba');
    sqpSign($this, $quote)->assertRedirect(sqpPath($this, $quote, '?listo=si'));
    expect(sqpText(sqpOpen($this, $quote)))->toContain('$100.000'); // el 50 % de 1.400.000 es 700.000: le faltan 100.000 del anticipo
});

it('el pago de una que venció entra y queda aceptada: pagar es aceptar', function () {
    $quote = sqtSent($this);
    $link = sqtCharge($this, $quote, 'inbox');
    $this->travelTo(now()->addDays(16));
    paidPay($this, $link);

    expect(sqtNow($this, $quote)->status)->toBe('accepted')->and(sqpText(sqpOpen($this, $quote)))->toContain('Quedó aceptada con tu pago')->toContain('Te falta $600.000');
});

it('si paga dos veces, la página le dice que se lo devuelven', function () {
    $quote = sqpAccepted($this, ['deposit_type' => 'none', 'deposit' => null]);
    sqpPost($this, $quote, 'pagar');
    [$one, $two] = [sqpLink($this, $quote), sqtStray($this, $quote, '1200000')];
    paidPay($this, $one, '9001');
    paidPay($this, $two, '9002');

    $text = sqpText(sqpOpen($this, $quote));
    expect($text)->toContain('Pagado $1.200.000')->toContain('Nos llegó un pago de más por $1.200.000')->toContain('te lo va a devolver')
        ->and(sqtMoney($this)['total'])->toBe('1200000.00')->and(sqtNotices('payment.duplicate'))->toHaveCount(1);
});

it('la página abierta se entera de lo que cambia sin decir nada de lo que tiene adentro', function () {
    $quote = sqpAccepted($this);
    $look = fn (string $more = '') => $this->withHeader('User-Agent', SQP_PHONE)->get(sqpPath($this, $quote, '/estado'.$more))->assertOk()->json();
    $before = $look();
    expect(array_keys($before))->toBe(['pulse', 'version'])->and($look())->toBe($before);

    sqpPost($this, $quote, 'pagar');
    expect($look())->toBe($before); // abrir el pago no cambia nada
    paidPayment($this, sqpLink($this, $quote));
    expect($look())->toBe($before)->and($look('?volvio=1')['pulse'])->not->toBe($before['pulse']); // al volver, le pregunta a la pasarela
});
