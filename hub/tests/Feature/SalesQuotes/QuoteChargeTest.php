<?php

use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Exceptions\LinkNotCreated;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\SalesQuotes\Events\QuoteMoved;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\QuoteAcceptance;
use App\Domain\SalesQuotes\QuoteCharge;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\QuoteMoney;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/QuoteFixtures.php';

/*
 * Cobrar una cotización (0.92.0, docs/diseno/venta-en-el-chat.md §2.3): un solo enlace vigente, por lo que toca y de la versión que la
 * persona vio. Pagar es aceptar. Lo que se paga de más se devuelve y lo que se paga de una que ya no era así, se avisa.
 */

beforeEach(fn () => sqtSetup($this));

function sqtMoneyOf($test, SalesQuote $quote): QuoteMoney
{
    return bookingIn($test->ws, fn () => QuoteMoney::of(sqtNow($test, $quote)));
}

it('cobra el anticipo con su chat y su lead, y pedirlo otra vez es el mismo enlace', function () {
    [$chat, $lead] = bookingIn($this->ws, function (): array {
        $web = ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'web', 'provider' => 'web', 'display_name' => 'Web', 'status' => 'active', 'external_id' => 'web-1']);

        return [
            Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->ana->id, 'channel_account_id' => $web->id, 'status' => 'open', 'opened_at' => now(), 'last_message_at' => now()]),
            Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->ana->id, 'origin' => 'manual', 'stage' => 'new']),
        ];
    });
    $quote = sqtSent($this, with: ['chat' => $chat, 'via' => 'inbox']);
    $link = sqtCharge($this, $quote, 'inbox');
    $again = sqtCharge($this, $quote);

    expect($link->only(['kind', 'amount', 'currency', 'concept', 'conversation_id', 'lead_id', 'contact_id', 'sales_quote_id', 'sales_quote_version', 'created_via', 'created_by']))
        ->toBe(['kind' => 'deposit', 'amount' => '600000.00', 'currency' => 'COP', 'concept' => 'Anticipo · Pintar la casa', 'conversation_id' => $chat->id, 'lead_id' => $lead->id,
            'contact_id' => $this->ana->id, 'sales_quote_id' => $quote->id, 'sales_quote_version' => 1, 'created_via' => 'inbox', 'created_by' => $this->owner->id])
        ->and($again->id)->toBe($link->id)->and($this->mp->created())->toBe(1)->and(sqtMoneyOf($this, $quote)->pending?->id)->toBe($link->id);
});

it('pagar el anticipo es aceptarla, sin abrir la página; después se cobra el resto y es una sola venta', function () {
    $quote = sqtSent($this);
    paidPay($this, sqtCharge($this, $quote));
    $money = sqtMoneyOf($this, $quote);

    expect(sqtNow($this, $quote)->only(['status', 'accepted_by', 'accepted_name', 'accepted_version']))->toBe(['status' => 'accepted', 'accepted_by' => 'payment', 'accepted_name' => null, 'accepted_version' => 1])
        ->and([$money->paid, $money->left, $money->kind, $money->next, $money->pending])->toBe(['600000.00', '600000.00', 'payment', '600000.00', null])
        ->and(sqtHistory($quote))->toBe(['created', 'sent', 'accepted'])
        ->and(sqtMoney($this))->toBe(['total' => '600000.00', 'sales' => 1])
        ->and(sqtRefused(fn () => sqtDo($this, fn (QuoteDesk $d) => $d->cancel($quote)))?->reason)->toBe('paid');

    $rest = sqtCharge($this, $quote);
    paidPay($this, $rest, '9002');
    $money = sqtMoneyOf($this, $quote);
    expect($rest->concept)->toBe('Saldo · Pintar la casa')->and([$money->left, $money->kind])->toBe(['0.00', null])
        ->and(sqtMoney($this))->toBe(['total' => '1200000.00', 'sales' => 1])
        ->and(sqtRefused(fn () => sqtCharge($this, $quote))?->reason)->toBe('settled')
        ->and(bookingIn($this->ws, fn () => QuoteCharge::owes(sqtNow($this, $quote))))->toBeFalse();
});

it('sin anticipo se cobra todo, y con lo opcional que marcó cambia el valor y se cierra el enlace de antes', function () {
    $quote = sqtSent($this, ['deposit_type' => null, 'deposit' => null]);
    $first = sqtCharge($this, $quote);
    sqtDo($this, fn (QuoteDesk $d) => $d->accept($quote, QuoteAcceptance::contact(1, [$quote->items[1]->publicId()], 'Ana Ruiz')));
    $second = sqtCharge($this, $quote);

    expect([$first->kind, $first->concept, $first->amount])->toBe(['payment', 'Pintar la casa', '1200000.00'])->and($second->amount)->toBe('1500000.00')
        ->and($first->refresh()->expires_at?->isFuture())->toBeFalse()->and($this->mp->closed())->toBe([$first->external_id])->and($second->refresh()->expires_at?->isFuture())->toBeTrue();
});

it('al cambiarla, retirarla o decir que no, el enlace que tenía ya no se paga; cambiar solo la fecha no lo toca', function () {
    $open = fn (PaymentLink $l): bool => $l->refresh()->expires_at?->isFuture() === true;
    $quote = sqtSent($this);
    $one = sqtCharge($this, $quote);
    sqtChange($this, $quote, ['valid_until' => '2027-02-01']);
    expect($open($one))->toBeTrue();
    sqtChange($this, $quote, ['terms' => 'Incluye limpieza.']); // el valor es el mismo, pero ya no es lo que vio
    $two = sqtCharge($this, $quote);
    expect($open($one))->toBeFalse()->and($two->id)->not->toBe($one->id)->and($two->sales_quote_version)->toBe(2);
    sqtDo($this, fn (QuoteDesk $d) => $d->decline($quote, 'contact'));
    expect($open($two))->toBeFalse()->and(sqtRefused(fn () => sqtCharge($this, $quote))?->reason)->toBe('declined');
    $gone = sqtSent($this);
    $three = sqtCharge($this, $gone);
    sqtDo($this, fn (QuoteDesk $d) => $d->cancel($gone));
    expect($open($three))->toBeFalse()->and($this->mp->closed())->toBe([$one->external_id, $two->external_id, $three->external_id]);
});

it('no cobra lo que no toca, y dice por qué', function () {
    $reason = fn (SalesQuote $q, ?int $seen = null) => sqtRefused(fn () => sqtCharge($this, $q, seen: $seen));
    $quote = sqtSent($this, ['valid_until' => '2027-01-05']);
    expect($reason(sqtDraft($this))?->reason)->toBe('draft');
    sqtChange($this, $quote, ['deposit' => '30']);
    expect($reason($quote, 1)?->changes)->toBe([['what' => 'deposit', 'from' => '600000.00', 'to' => '360000.00']])->and($reason($quote, 1)?->reason)->toBe('changed');

    // Con un pago en camino no se cobra otra vez.
    $link = sqtCharge($this, $quote, seen: 2);
    $link->forceFill(['processing_at' => now()])->save();
    expect($reason($quote)?->reason)->toBe('processing');
    $link->forceFill(['processing_at' => null])->save();

    $this->travel(2)->days();
    expect($reason($quote)?->reason)->toBe('expired');
    $other = sqtSent($this);
    $this->account->forceFill(['currency' => 'USD'])->save();
    expect($reason($other)?->reason)->toBe('currency');
    $this->account->forceFill(['currency' => 'COP', 'status' => 'error'])->save();
    expect($reason($other)?->reason)->toBe('no_account')->and($reason($other)?->getMessage())->toContain('Conexiones → Cobros');
});

it('el enlace de una que no han aceptado se acaba con ella; el de una aceptada dura tres días', function () {
    $quote = sqtSent($this, ['valid_until' => '2027-01-05']);
    expect(sqtCharge($this, $quote)->expires_at?->toIso8601ZuluString())->toBe('2027-01-06T04:59:59Z');
    sqtDo($this, fn (QuoteDesk $d) => $d->accept($quote, QuoteAcceptance::staff($this->owner->id)));
    PaymentLink::withoutWorkspaceScope()->update(['expires_at' => now()]);
    expect(sqtCharge($this, $quote)->expires_at?->toIso8601ZuluString())->toBe('2027-01-07T13:00:00Z');
});

it('un pago de una que el negocio cambió mientras venía en camino cuenta, pero la nueva no queda aceptada sola', function () {
    Event::fake([QuoteMoved::class]);
    $told = fn (): int => Event::dispatched(QuoteMoved::class, fn (QuoteMoved $e) => $e->kind === 'paid_anyway')->count();
    $quote = sqtSent($this);
    $link = sqtCharge($this, $quote);
    sqtChange($this, $quote, ['deposit' => '80']);
    paidPay($this, $link);
    $this->travel(20)->minutes();
    $this->artisan('igr:sales-quotes:tick')->assertSuccessful();

    expect(sqtNow($this, $quote)->status)->toBe('sent')->and($told())->toBe(1)
        ->and(sqtMoney($this))->toBe(['total' => '600000.00', 'sales' => 1])
        ->and([sqtMoneyOf($this, $quote)->paid, sqtMoneyOf($this, $quote)->next])->toBe(['600000.00', '360000.00']); // lo que falta del anticipo nuevo

    // Y el de una retirada, también una sola vez.
    $gone = sqtSent($this);
    $late = sqtCharge($this, $gone);
    sqtDo($this, fn (QuoteDesk $d) => $d->cancel($gone));
    paidPay($this, $late, '9002');
    expect(sqtNow($this, $gone)->status)->toBe('cancelled')->and($told())->toBe(2)->and($late->refresh()->counts_in)->toBe('charge');
});

it('una que venció mientras el pago venía en camino queda aceptada con el precio que tenía', function () {
    $quote = sqtSent($this, ['valid_until' => '2027-01-05']);
    $link = sqtCharge($this, $quote);
    $this->travel(3)->days();
    $this->artisan('igr:sales-quotes:tick')->assertSuccessful();
    expect(sqtNow($this, $quote)->status)->toBe('expired');
    paidPay($this, $link);

    expect(sqtNow($this, $quote)->only(['status', 'accepted_by']))->toBe(['status' => 'accepted', 'accepted_by' => 'payment']);
});

it('un pago que llega cuando ya no debe nada no suma: hay que devolverlo, y al cliente no se le dan las gracias', function () {
    $quote = sqtSent($this);
    [$one, $two] = [sqtStray($this, $quote, '1200000'), sqtStray($this, $quote, '1200000')];
    paidPay($this, $one);
    expect($two->refresh()->expires_at?->isFuture())->toBeFalse(); // al pagar uno, el otro se cierra
    paidPay($this, $two, '9002');

    expect(sqtMoney($this))->toBe(['total' => '1200000.00', 'sales' => 1])
        ->and($two->refresh()->only(['status', 'counts_in', 'review_reason']))->toBe(['status' => 'paid', 'counts_in' => null, 'review_reason' => 'duplicate'])
        ->and(sqtAudit($this, 'payments.duplicate')->changes)->toMatchArray(['payment' => '9002'])
        ->and(implode(' ', sqtNotices('payment.')))->toContain('9002');
});

it('un pago devuelto deja de contar, y vuelve a deber', function () {
    $quote = sqtSent($this, ['deposit_type' => null, 'deposit' => null]);
    $link = sqtCharge($this, $quote);
    paidPay($this, $link);
    $this->mp->payments['9001']['status'] = 'refunded';
    paidNotify($this)->assertOk();

    expect($link->refresh()->status)->toBe('refunded')->and(sqtMoneyOf($this, $quote)->left)->toBe('1200000.00')->and(sqtNow($this, $quote)->status)->toBe('accepted');
});

it('el reloj retoma un pago cuya cotización no se enteró', function () {
    $quote = sqtSent($this);
    $link = sqtCharge($this, $quote);
    // El pago quedó guardado y el servidor se apagó antes de contarlo.
    PaymentLink::withoutWorkspaceScope()->whereKey($link->id)->update(['status' => 'paid', 'counts_in' => 'charge', 'paid_at' => now()->subMinutes(10), 'paid_amount' => '600000', 'updated_at' => now()->subMinutes(10)]);
    $this->artisan('igr:sales-quotes:tick')->assertSuccessful();

    expect(sqtNow($this, $quote)->status)->toBe('accepted');
});

it('si la pasarela no responde no queda un cobro a medias, y se puede volver a intentar', function () {
    $quote = sqtSent($this);
    $this->mp->down = true;
    expect(fn () => sqtCharge($this, $quote))->toThrow(LinkNotCreated::class)->and(PaymentLink::withoutWorkspaceScope()->count())->toBe(0);
    $this->mp->down = false;
    expect(sqtCharge($this, $quote)->url)->not->toBeNull();
});

it('lo que pagó por fuera se anota en la cotización: la acepta aunque haya vencido, cierra el enlace que ya no toca y se puede deshacer', function () {
    $quote = sqtSent($this, ['valid_until' => '2027-01-05']);
    $link = sqtCharge($this, $quote);
    $record = fn (string $amount, string $id) => bookingIn($this->ws, fn () => app(QuoteCharge::class)->record($quote, $amount, 'cash', 'Recibo 14', $this->owner->id, $id));
    $this->travel(3)->days();
    $paid = $record('600000', $id = (string) Str::uuid());
    $again = $record('600000', $id);

    expect($paid->only(['provider', 'kind', 'concept', 'status', 'paid_amount', 'counts_in', 'created_via', 'sales_quote_id', 'note', 'payment_method']))
        ->toBe(['provider' => 'manual', 'kind' => 'deposit', 'concept' => 'Anticipo · Pintar la casa', 'status' => 'paid', 'paid_amount' => '600000.00', 'counts_in' => 'charge', 'created_via' => 'quote',
            'sales_quote_id' => $quote->id, 'note' => 'Recibo 14', 'payment_method' => 'cash'])
        ->and($again->id)->toBe($paid->id)->and($link->refresh()->expires_at?->isFuture())->toBeFalse()
        ->and(sqtNow($this, $quote)->only(['status', 'accepted_by']))->toBe(['status' => 'accepted', 'accepted_by' => 'payment'])
        ->and(sqtMoney($this))->toBe(['total' => '600000.00', 'sales' => 1])
        ->and(sqtAudit($this, 'payments.recorded')->changes)->toMatchArray(['number' => 1, 'amount' => '600000.00', 'method' => 'cash']);

    // Ni más de lo que falta, ni una segunda vez.
    expect(fn () => $record('600001', (string) Str::uuid()))->toThrow(ValidationException::class, 'Falta $600.000 por pagar')
        ->and(fn () => $record('0', (string) Str::uuid()))->toThrow(ValidationException::class);
    $record('600000', (string) Str::uuid());
    expect(sqtRefused(fn () => $record('1000', (string) Str::uuid()))?->reason)->toBe('settled');

    // Se anotó mal: vuelve a deber y sigue aceptada.
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/payments/links/{$paid->publicId()}/undo")->assertOk()->assertJsonPath('link.status', 'cancelled');
    expect(sqtMoneyOf($this, $quote)->left)->toBe('600000.00')->and(sqtNow($this, $quote)->status)->toBe('accepted')->and(sqtMoney($this))->toBe(['total' => '600000.00', 'sales' => 1]);
});

it('un pago anotado en la cotización gana su lead, que vale la cotización y suma lo que pagó; el de una retirada o un borrador no se anota', function () {
    $lead = bookingIn($this->ws, fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->ana->id, 'origin' => 'manual', 'stage' => 'new']));
    $record = fn (SalesQuote $q) => bookingIn($this->ws, fn () => app(QuoteCharge::class)->record($q, '500000', 'transfer', null, $this->owner->id, (string) Str::uuid()));
    $quote = sqtSent($this);
    $paid = $record($quote);

    expect($paid->only(['lead_id', 'counts_in', 'kind']))->toBe(['lead_id' => $lead->id, 'counts_in' => 'lead', 'kind' => 'deposit'])
        ->and(bookingIn($this->ws, fn () => $lead->refresh()->only(['stage', 'value_ws'])))->toBe(['stage' => 'won', 'value_ws' => '1200000.00'])->and(sqtMoney($this)['total'])->toBe('500000.00')
        ->and(sqtMoneyOf($this, $quote)->next)->toBe('100000.00')
        ->and(sqtRefused(fn () => $record(sqtDraft($this)))?->reason)->toBe('draft');
    $gone = sqtSent($this);
    sqtDo($this, fn (QuoteDesk $d) => $d->cancel($gone));
    expect(sqtRefused(fn () => $record($gone))?->reason)->toBe('cancelled');
});

it('un pago anotado en una cotización sin lead solo lo deshace quien ve a todos los clientes o quien lo anotó', function () {
    $quote = sqtSent($this);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $record = fn (string $user) => bookingIn($this->ws, fn () => app(QuoteCharge::class)->record($quote, '100000', 'cash', null, $user, (string) Str::uuid()));
    [$mine, $other] = [$record($agent->id), $record($this->owner->id)];
    $undo = fn (PaymentLink $l) => $this->actingAs($agent)->postJson("/api/w/{$this->ws->publicId()}/payments/links/{$l->publicId()}/undo");

    $undo($other)->assertNotFound();
    $undo($mine)->assertOk();
});
