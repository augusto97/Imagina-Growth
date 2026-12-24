<?php

use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Watches\WatchedMoments;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\QuoteDesk;
use Tests\Feature\Flows\Support\WaitingFlows;

require_once __DIR__.'/../SalesQuotes/QuoteFixtures.php';

uses(WaitingFlows::class);

/*
 * «Una cotización lleva dos días sin respuesta» (0.93.0, docs/diseno/reglas-y-ritmo.md §2.1): cuenta desde lo último que el negocio hizo con
 * ella, y nunca si es el negocio el que debe la respuesta.
 */

beforeEach(function () {
    $this->waitingWorld('2027-01-04 08:00:00');
    $this->ana = $this->contact;
});

/** Pasa por la mesa de las cotizaciones, como en el panel. */
function wqtDo($test, Closure $do): SalesQuote
{
    return $test->inside(fn () => $do(app(QuoteDesk::class)));
}

function wqtSent($test, array $more = []): SalesQuote
{
    return wqtDo($test, fn (QuoteDesk $d) => $d->sent($d->create(sqtInput($more), $test->contact, userId: $test->owner->id), 'whatsapp', $test->owner->id));
}

it('entra la que el cliente tiene hace dos días sin contestar, con lo que dice la cotización', function () {
    $this->waitingFlow($this->watchOf('quote_unanswered', 2, 'days'));
    $quote = wqtSent($this);
    wqtDo($this, fn (QuoteDesk $d) => $d->create(sqtInput(['title' => 'Un borrador']), $this->contact, userId: $this->owner->id));

    $this->later(2860);
    expect($this->entered())->toBe([]);
    $this->later(60);

    expect($this->entered())->toBe([$quote->id])
        ->and($this->runs()[0]->context['props'])->toEqual(['source' => 'document', 'lead_id' => $this->runs()[0]->context['props']['lead_id'], 'quote_id' => $quote->publicId(), 'service' => 'Pintar la casa', 'value' => '1200000.00', 'currency' => 'COP']);
});

it('verla no es contestar: sigue contando desde que se mandó', function () {
    $this->waitingFlow($this->watchOf('quote_unanswered', 2, 'days'));
    $quote = wqtSent($this);
    $this->travel(1)->days();
    wqtDo($this, fn (QuoteDesk $d) => $d->opened($quote));

    $this->later(1500);

    expect($this->entered())->toBe([$quote->id]);
});

it('vuelve a contar cuando el negocio la cambia, le da otra fecha o la recuerda', function () {
    $this->waitingFlow($this->watchOf('quote_unanswered', 2, 'days'));
    $quote = wqtSent($this);
    $this->travel(47)->hours();
    $changed = wqtDo($this, function (QuoteDesk $d) use ($quote) {
        $now = SalesQuote::query()->with('items')->findOrFail($quote->id);

        return $d->change($now, sqtInput(['title' => 'Pintar la casa y el garaje']), $now->revision, $this->owner->id);
    });
    expect($changed->waiting_since->equalTo(now()->startOfSecond()))->toBeTrue();

    $this->later(120);
    expect($this->entered())->toBe([]);
    $this->later(2820);
    expect($this->entered())->toBe([$quote->id]);

    // Le dio más tiempo: si vuelve a pasar, vuelve a entrar.
    $this->travel(1)->minutes();
    wqtDo($this, fn (QuoteDesk $d) => $d->renew($quote, now()->addDays(20)->toDateString(), $this->owner->id));
    $this->later(2920);
    expect($this->entered())->toBe([$quote->id, $quote->id]);
});

it('no espera nada si contestó, si preguntó o si ya no vale', function (string $what) {
    $this->waitingFlow($this->watchOf('quote_unanswered', 2, 'days'));
    $quote = wqtSent($this, ['valid_days' => 10]);
    $this->travel(1)->hours();
    match ($what) {
        'la aceptó' => $this->inside(fn () => SalesQuote::query()->whereKey($quote->id)->update(['status' => 'accepted', 'accepted_at' => now()])),
        'la rechazó' => $this->inside(fn () => SalesQuote::query()->whereKey($quote->id)->update(['status' => 'declined'])),
        'se venció' => $this->inside(fn () => SalesQuote::query()->whereKey($quote->id)->update(['expires_at' => now()->addHours(5)])),
        'preguntó algo' => wqtDo($this, fn (QuoteDesk $d) => $d->asked($quote, 'question')),
        'es un proveedor' => $this->contact->forceFill(['relationship' => 'supplier'])->save(),
    };

    $this->later(2940);

    expect($this->entered())->toBe([]);
})->with(['la aceptó', 'la rechazó', 'se venció', 'preguntó algo', 'es un proveedor']);

it('si la acepta mientras espera, la automatización termina', function () {
    $this->waitingFlow($this->watchOf('quote_unanswered', 2, 'days'), [$this->messageStep('uno'), $this->waitStep(1, 'days'), $this->messageStep('dos')]);
    $quote = wqtSent($this);
    $this->later(2940);
    expect($this->sent->dispatched)->toHaveCount(1);

    $this->inside(fn () => SalesQuote::query()->whereKey($quote->id)->update(['status' => 'accepted', 'accepted_at' => now()]));
    $this->later(1500);

    [$run] = $this->runs();
    expect($this->sent->dispatched)->toHaveCount(1)->and([$run->status, $run->exit_reason])->toBe([FlowRun::EXITED, 'not_needed']);
});

it('se ofrece a quien ya mandó una cotización', function () {
    $offered = fn (): bool => $this->inside(fn () => app(WatchedMoments::class)->get('quote_unanswered')->available($this->ws));

    expect($offered())->toBeFalse();
    wqtSent($this);
    expect($offered())->toBeTrue();
});
