<?php

use App\Domain\SalesQuotes\Jobs\AcceptPaidQuote;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Models\SalesQuoteEvent;
use App\Domain\SalesQuotes\Models\SalesQuoteItem;
use App\Domain\SalesQuotes\QuoteCharge;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\QuoteLink;
use App\Domain\SalesQuotes\Support\QuoteMoney;
use App\Domain\SalesQuotes\Support\QuotePrivacy;
use App\Domain\SalesQuotes\Support\QuoteSettings;
use Illuminate\Database\Eloquent\ModelNotFoundException;

require_once __DIR__.'/../Feature/SalesQuotes/QuoteFixtures.php';

/*
 * Las cotizaciones (0.92.0) no cruzan negocios: ni verlas, ni cambiarlas, ni abrir su enlace, ni aceptarlas con un pago de otro, ni usar un
 * producto o un servicio de otro.
 */

it('un negocio no ve, no cambia ni cobra las cotizaciones de otro', function () {
    sqtSetup($this); // el otro negocio, con una mandada y un cobro
    $theirs = sqtSent($this, ['terms' => 'Lo de ellos']);
    $charge = sqtCharge($this, $theirs);
    $line = SalesQuoteItem::withoutWorkspaceScope()->where('quote_id', $theirs->id)->first();
    $mine = $this->workspaceFor($this->userWith2fa(), 'Mi negocio');
    $mine->forceFill(['timezone' => 'America/Bogota', 'country' => 'CO', 'currency' => 'COP'])->save();
    $luz = bookingContact($mine, ['first_name' => 'Luz', 'email' => 'luz@example.com', 'phone' => '+573009998877']);
    $in = fn (Closure $do) => bookingIn($mine, fn () => $do(app(QuoteDesk::class)));

    expect($in(fn () => [SalesQuote::query()->count(), SalesQuoteItem::query()->count(), SalesQuoteEvent::query()->count()]))->toBe([0, 0, 0])
        ->and($in(fn () => QuoteLink::find($mine, QuoteLink::token($theirs))))->toBeNull()
        ->and($in(fn () => QuoteSettings::start($mine)['terms']))->toBeNull()
        ->and($in(fn () => QuoteMoney::of($theirs)->pending))->toBeNull()
        ->and($in(fn () => QuotePrivacy::export([$this->ana->id])))->toBe([])
        ->and($in(fn () => QuotePrivacy::forget($mine->id, [$this->ana->id])))->toBe(0);
    foreach ([fn (QuoteDesk $d) => $d->sent($theirs, 'link'), fn (QuoteDesk $d) => $d->cancel($theirs), fn (QuoteDesk $d) => $d->opened($theirs), fn (QuoteDesk $d) => $d->renew($theirs, '2027-02-01')] as $step) {
        expect(fn () => $in($step))->toThrow(ModelNotFoundException::class);
    }

    // Un renglón con el código, el producto o el servicio de otro es un renglón nuevo, escrito a mano.
    $own = $in(fn (QuoteDesk $d) => $d->create(sqtInput(['lines' => [['id' => $line->publicId(), 'name' => 'Mío', 'quantity' => '1', 'price' => '1000', 'service_id' => $this->service->publicId()]]]), $luz));
    expect($own->items[0]->only(['source', 'booking_service_id', 'source_price']))->toBe(['source' => 'hand', 'booking_service_id' => null, 'source_price' => null])
        ->and($own->items[0]->id)->not->toBe($line->id)->and($line->refresh()->name)->toBe('Pintar fachada e interiores')
        ->and($in(fn (QuoteDesk $d) => $d->sent($own, 'link'))->number)->toBe(1); // cada negocio lleva su cuenta

    expect(fn () => $in(fn () => app(QuoteCharge::class)->handle($theirs, 'quote')))->toThrow(ModelNotFoundException::class);

    // Un pago de ellos con mi espacio de trabajo no acepta nada.
    $charge->forceFill(['status' => 'paid', 'counts_in' => 'charge', 'paid_at' => now(), 'paid_amount' => '600000'])->save();
    AcceptPaidQuote::dispatchSync($mine->id, $charge->id);
    expect(sqtNow($this, $theirs)->status)->toBe('sent');
});
