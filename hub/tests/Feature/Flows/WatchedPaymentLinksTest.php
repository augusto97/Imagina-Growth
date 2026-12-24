<?php

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Watches\WatchedMoments;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Support\Pipelines;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\WaitingFlows;

uses(WaitingFlows::class);

/*
 * «Un enlace de pago lleva un día sin pagarse» (0.93.0, docs/diseno/reglas-y-ritmo.md §2.1): nunca se le recuerda a quien ya pagó.
 */

beforeEach(fn () => $this->waitingWorld());

/** @param array<string, mixed> $attrs */
function wplLink($test, array $attrs = [], ?Contact $contact = null): PaymentLink
{
    return $test->inside(fn () => PaymentLink::query()->create($attrs + ['workspace_id' => $test->ws->id, 'provider' => 'wompi', 'contact_id' => ($contact ?? $test->contact)->id, 'kind' => 'payment',
        'concept' => 'Diseño del logo', 'amount' => '150000.00', 'currency' => 'COP', 'status' => 'pending', 'external_id' => Str::random(8), 'url' => 'https://checkout.wompi.co/l/'.Str::random(6),
        'expires_at' => now()->addDays(10)]));
}

/** @param array<string, mixed> $attrs */
function wplSet($test, PaymentLink $link, array $attrs): void
{
    $test->inside(fn () => PaymentLink::query()->whereKey($link->id)->update($attrs));
}

it('entra el que nadie ha pagado, con lo que dice el enlace', function () {
    $this->waitingFlow($this->watchOf('payment_link_unpaid', 1, 'days'));
    $link = wplLink($this, ['kind' => 'deposit']);

    $this->later(1420);
    expect($this->entered())->toBe([]);
    $this->later(40);

    expect($this->entered())->toBe([$link->id])->and($this->runs()[0]->context['props'])->toEqual([
        'payment_link_id' => $link->publicId(), 'kind' => 'deposit', 'amount' => '150000.00', 'currency' => 'COP', 'provider' => 'wompi', 'source' => 'inbox',
    ]);
});

it('no entra el que ya no espera un pago', function (array $attrs) {
    $this->waitingFlow($this->watchOf('payment_link_unpaid', 1, 'days'));
    wplSet($this, wplLink($this), array_map(fn ($v) => is_callable($v) ? $v() : $v, $attrs));

    $this->later(1460);

    expect($this->entered())->toBe([]);
})->with([
    'pagado' => [['status' => 'paid', 'paid_at' => fn () => now()]],
    'anulado' => [['status' => 'cancelled']],
    'devuelto' => [['status' => 'refunded']],
    'vencido' => [['expires_at' => fn () => now()->addHours(5)]],
    'con un PSE en proceso' => [['processing_at' => fn () => now()]],
    'pagado a medias' => [['received_amount' => '50000.00', 'review_reason' => 'short']],
    'de una hora apartada: la agenda ya le avisa' => [['booking_id' => '01JDZZZZZZZZZZZZZZZZZZZZZZ']],
    'de alguien que pidió borrar sus datos' => [['contact_id' => null]],
]);

it('no le recuerda a quien pagó por otro lado', function (Closure $otherWay) {
    $this->waitingFlow($this->watchOf('payment_link_unpaid', 1, 'days'));
    $link = wplLink($this, ['sales_quote_id' => '01JDZZZZZZZZZZZZZZZZZZZZZZ']);
    $this->travel(2)->hours();
    $otherWay($this, $link);

    $this->later(1460);

    expect($this->entered())->toBe([]);
})->with([
    'le mandaron otro enlace por lo mismo y lo pagó' => [fn ($t) => wplLink($t, ['status' => 'paid', 'paid_at' => now(), 'expires_at' => null])],
    'pagó en el negocio y lo anotaron' => [fn ($t) => wplLink($t, ['provider' => 'manual', 'concept' => 'Pago en el negocio', 'status' => 'paid', 'paid_at' => now(), 'url' => null])],
    'pagó otra parte de la misma cotización' => [fn ($t, $l) => wplLink($t, ['concept' => 'Todo', 'sales_quote_id' => $l->sales_quote_id, 'status' => 'paid', 'paid_at' => now()])],
]);

it('con dos enlaces por lo mismo solo recuerda el último', function () {
    $this->waitingFlow($this->watchOf('payment_link_unpaid', 1, 'days'));
    wplLink($this);
    $last = wplLink($this); // en el mismo segundo
    $other = wplLink($this, ['concept' => 'Tarjetas']);

    $this->later(1460);

    expect($this->entered())->toEqualCanonicalizing([$last->id, $other->id]);
});

it('un pago de antes por lo mismo no apaga el de ahora', function () {
    $this->waitingFlow($this->watchOf('payment_link_unpaid', 1, 'days'));
    wplSet($this, wplLink($this, ['concept' => 'Mensualidad']), ['status' => 'paid', 'paid_at' => now()->subMonth(), 'created_at' => now()->subMonth()]);
    $now = wplLink($this, ['concept' => 'Mensualidad']);

    $this->later(1460);

    expect($this->entered())->toBe([$now->id]);
});

it('el de un lead que se perdió o que compró de otra forma no espera; el de uno que se ganó con otro enlace, sí', function (array $closed, bool $waits) {
    $this->waitingFlow($this->watchOf('payment_link_unpaid', 1, 'days'));
    $lead = $this->inside(fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'pipeline_id' => Pipelines::default($this->ws->id)->id, 'contact_id' => $this->contact->id, 'stage' => 'new', 'origin' => 'form', 'stage_changed_at' => now()]));
    $link = wplLink($this, ['lead_id' => $lead->id]);
    $this->travel(1)->hours();
    $this->inside(fn () => Lead::query()->whereKey($lead->id)->update(array_map(fn ($v) => $v === 'ahora' ? now() : $v, $closed)));

    $this->later(1460);

    expect($this->entered())->toBe($waits ? [$link->id] : []);
})->with([
    'se perdió' => [['lost_at' => 'ahora'], false],
    'lo ganó el equipo' => [['won_at' => 'ahora'], false],
    'lo ganó otro enlace: el anticipo' => [['won_at' => 'ahora', 'won_by_payment' => true], true],
]);

it('el saldo de una cita espera mientras se deba', function () {
    $this->waitingFlow($this->watchOf('payment_link_unpaid', 1, 'days'));
    [$owes, $paid] = $this->inside(fn () => array_map(fn (string $due) => Appointment::query()->forceCreate(['workspace_id' => $this->ws->id, 'service_id' => '01JDZZZZZZZZZZZZZZZZZZZZZZ', 'contact_id' => $this->contact->id,
        'status' => 'confirmed', 'starts_at' => now()->addDays(5), 'ends_at' => now()->addDays(5)->addHour(), 'balance_due' => $due]), ['80000.00', '0.00']));
    $link = wplLink($this, ['kind' => 'balance', 'concept' => 'Saldo · Limpieza', 'balance_for' => $owes->id]);
    wplLink($this, ['kind' => 'balance', 'concept' => 'Saldo · Control', 'balance_for' => $paid->id]);

    $this->later(1460);

    expect($this->entered())->toBe([$link->id]);
});

it('si paga mientras espera el segundo mensaje, no lo recibe', function () {
    $this->waitingFlow($this->watchOf('payment_link_unpaid', 1, 'days'), [$this->messageStep('uno'), $this->waitStep(2, 'hours'), $this->messageStep('dos')]);
    $link = wplLink($this);
    $this->later(1460);
    expect($this->sent->dispatched)->toHaveCount(1);

    wplSet($this, $link, ['status' => 'paid', 'paid_at' => now()]);
    $this->later(125);

    [$run] = $this->runs();
    expect($this->sent->dispatched)->toHaveCount(1)->and([$run->status, $run->exit_reason])->toBe([FlowRun::EXITED, 'not_needed']);
});

it('se ofrece con una pasarela conectada', function () {
    $moment = app(WatchedMoments::class)->get('payment_link_unpaid');
    $offered = fn (): bool => $this->inside(fn () => $moment->available($this->ws));

    expect($offered())->toBeFalse();
    $this->inside(fn () => PaymentAccount::query()->create(['workspace_id' => $this->ws->id, 'provider' => 'wompi', 'name' => 'Wompi', 'mode' => 'production', 'currency' => 'COP', 'country' => 'CO',
        'is_default' => true, 'status' => 'active', 'external_id' => 'w', 'config' => []]));
    expect($offered())->toBeTrue();
});
