<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Notices\Models\Notice;
use App\Domain\Payments\Actions\ReversePaymentLink;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Models\AuditLog;
use Carbon\CarbonImmutable;

require_once __DIR__.'/../Bookings/PaidBookingFixtures.php';

/*
 * Devolver una parte de un cobro en Mercado Pago (0.84.0, K28): el pago sigue aprobado y dice cuánto se devolvió. Lo cobrado baja en
 * esa parte en todas las cifras, una sola vez, y el equipo se entera. El Mercado Pago es de mentiras.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'America/Bogota'));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->connectedSite($this->ws);
    $this->mailer = FakeMessageDispatcher::install();
    paidSetup($this);
    $this->ana = bookingContact($this->ws);
    $this->chat = paidChat($this, $this->ana);
    $this->lead = bookingIn($this->ws, function () {
        $pipeline = Pipelines::default($this->ws->id);

        return Lead::query()->create(['workspace_id' => $this->ws->id, 'pipeline_id' => $pipeline->id, 'contact_id' => $this->ana->id, 'stage' => Pipelines::firstOpen($pipeline),
            'origin' => 'whatsapp', 'score' => 40, 'temperature' => 'warm', 'score_reasons' => [], 'source' => ['channel' => 'whatsapp'], 'last_activity_at' => now(), 'owner_id' => $this->owner->id]);
    });
    $this->charge = fn (array $more = []): PaymentLink => bookingIn($this->ws, fn () => PaymentLink::query()->create($more + [
        'workspace_id' => $this->ws->id, 'payment_account_id' => $this->account->id, 'provider' => 'mercadopago', 'contact_id' => $this->ana->id, 'conversation_id' => $this->chat->id,
        'lead_id' => $this->lead->id, 'kind' => 'payment', 'concept' => 'Diseño del logo', 'amount' => '150000.00', 'currency' => 'COP', 'status' => 'pending', 'created_via' => 'inbox',
        'created_by' => $this->owner->id, 'external_id' => 'pref-1', 'url' => 'https://www.mercadopago.com.co/pagar', 'expires_at' => now()->addDays(3),
    ]));
    // Lo que se ha devuelto de ese pago en Mercado Pago, en total, y su aviso.
    $this->back = function (string $id, float $total): void {
        $this->mp->payments[$id]['transaction_amount_refunded'] = $total;
        paidNotify($this, $id)->assertOk();
    };
    $this->money = fn (): string => app(MoneyGenerated::class)->forWorkspace($this->ws, CarbonImmutable::now()->startOfMonth(), CarbonImmutable::now()->addDay())['store_total'];
    $this->notices = fn (): array => bookingIn($this->ws, fn () => Notice::query()->where('kind', 'payment.refunded')->orderBy('id')->get()->map(fn (Notice $n) => $n->title.' '.$n->body)->all());
});

/** @return array{0: string, 1: string|null, 2: string|null} cómo está, lo cobrado y lo devuelto a medias */
function refundOf(PaymentLink $link): array
{
    $link->refresh();

    return [$link->status, $link->paid_amount, $link->refunded_amount];
}

it('devolver una parte baja lo cobrado en todas las cifras, se dice una vez y la siguiente parte se suma', function () {
    $link = ($this->charge)();
    paidPay($this, $link);
    $won = $this->lead->refresh()->won_at;
    expect(refundOf($link))->toBe(['paid', '150000.00', null])->and(($this->money)())->toBe('150000.00');

    ($this->back)('9001', 50000);
    paidNotify($this)->assertOk(); // Mercado Pago manda cada aviso dos veces
    expect(refundOf($link))->toBe(['paid', '100000.00', '50000.00'])->and(($this->money)())->toBe('100000.00')
        ->and($this->lead->refresh()->value_ws)->toBe('100000.00')->and($this->lead->won_at)->toEqual($won);
    $events = bookingIn($this->ws, fn () => ConversationEvent::query()->where('kind', 'payment_link')->orderBy('id')->get()->pluck('data')->all());
    expect($events)->toHaveCount(2)->and($events[1])->toMatchArray(['status' => 'refunded', 'amount' => '50000.00', 'left' => '100000.00', 'concept' => 'Diseño del logo']);
    expect(($this->notices)())->toHaveCount(1)->and(($this->notices)()[0])->toContain('$50.000')->toContain('Quedan cobrados $100.000');

    ($this->back)('9001', 80000);
    expect(refundOf($link))->toBe(['paid', '70000.00', '80000.00'])->and(($this->money)())->toBe('70000.00')->and(($this->notices)())->toHaveCount(2)->and(($this->notices)()[1])->toContain('$30.000');
    $audits = bookingIn($this->ws, fn () => AuditLog::query()->where('action', 'payments.link_refunded')->orderBy('id')->get()->pluck('changes')->all());
    expect($audits)->toHaveCount(2)->and($audits[1])->toMatchArray(['amount' => '30000.00', 'kept' => '70000.00', 'reason' => 'refunded']);

    // Después devuelven el resto: el cobro queda devuelto, con todo lo que se había pagado para la historia.
    $this->mp->payments['9001']['status'] = 'refunded';
    ($this->back)('9001', 150000);
    expect(refundOf($link))->toBe(['refunded', '150000.00', null])->and(($this->money)())->toBe('0.00')->and($this->lead->refresh()->won_at)->toBeNull();
});

it('pagó con dos medios y le devuelven uno: el otro sigue contando', function () {
    $link = ($this->charge)();
    paidPayment($this, $link, '9001', ['transaction_amount' => 100000]);
    paidPay($this, $link, '9002', ['transaction_amount' => 50000]);
    expect(refundOf($link))->toBe(['paid', '150000.00', null]);

    $this->mp->payments['9002']['status'] = 'refunded';
    ($this->back)('9002', 50000);
    expect(refundOf($link))->toBe(['paid', '100000.00', '50000.00'])->and(($this->money)())->toBe('100000.00')->and($this->lead->refresh()->value_ws)->toBe('100000.00');

    $this->mp->payments['9001']['status'] = 'refunded';
    ($this->back)('9001', 100000);
    expect(refundOf($link))->toBe(['refunded', '150000.00', null])->and(($this->money)())->toBe('0.00');
});

it('lo que el equipo ya anotó no se descuenta otra vez cuando avisa la pasarela', function () {
    $link = ($this->charge)();
    paidPay($this, $link);
    bookingIn($this->ws, fn () => app(ReversePaymentLink::class)->part($link, '50000', $this->owner->id));
    expect(refundOf($link))->toBe(['paid', '100000.00', '50000.00']);
    ($this->back)('9001', 50000);
    expect(refundOf($link))->toBe(['paid', '100000.00', '50000.00'])->and(($this->notices)())->toBe([]);
    // En la pasarela devolvieron más de lo que se había anotado: solo baja la diferencia.
    ($this->back)('9001', 60000);
    expect(refundOf($link))->toBe(['paid', '90000.00', '60000.00'])->and(($this->money)())->toBe('90000.00');
});

it('un pago por menos al que le devuelven una parte dice lo que queda y lo que falta', function () {
    $link = ($this->charge)();
    paidPay($this, $link, extra: ['transaction_amount' => 100000]);
    expect($link->refresh()->only(['status', 'review_reason', 'received_amount']))->toBe(['status' => 'pending', 'review_reason' => 'short', 'received_amount' => '100000.00']);
    ($this->back)('9001', 40000);
    expect($link->refresh()->only(['status', 'review_reason', 'received_amount']))->toBe(['status' => 'pending', 'review_reason' => 'short', 'received_amount' => '60000.00']);
});

it('un pago que se encuentra cuando ya le habían devuelto una parte cuenta por lo que quedó', function () {
    $link = ($this->charge)();
    paidPayment($this, $link, extra: ['transaction_amount_refunded' => 50000]); // el aviso nunca llegó
    $this->travel(15)->minutes();
    $this->artisan('igr:payments:check')->assertSuccessful();
    expect(refundOf($link))->toBe(['paid', '100000.00', '50000.00'])->and($this->lead->refresh()->value_ws)->toBe('100000.00')->and(($this->money)())->toBe('100000.00');
});

it('pagó dos veces: devolver una parte de uno no lo da por resuelto y devolverlo entero sí', function () {
    $link = ($this->charge)();
    paidPay($this, $link);
    paidPay($this, $link, '9002');
    expect($link->refresh()->review_reason)->toBe('duplicate');
    ($this->back)('9002', 50000);
    expect(refundOf($link))->toBe(['paid', '150000.00', null])->and($link->review_reason)->toBe('duplicate');
    $this->mp->payments['9002']['status'] = 'refunded';
    ($this->back)('9002', 150000);
    expect(refundOf($link))->toBe(['paid', '150000.00', null])->and($link->review_reason)->toBeNull();
});

it('«Cobros» y el archivo dicen cuánto se devolvió y suman lo que queda', function () {
    $link = ($this->charge)();
    paidPay($this, $link);
    ($this->back)('9001', 50000);
    $res = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/payments/links?state=paid")->assertOk();
    expect($res->json('data.0'))->toMatchArray(['status' => 'paid', 'amount' => '150000.00', 'paid_amount' => '100000.00', 'refunded_amount' => '50000.00'])
        ->and($res->json('totals.paid.amounts'))->toBe([['currency' => 'COP', 'amount' => '100000.00']]);
    $csv = $this->actingAs($this->owner)->get("/api/w/{$this->ws->publicId()}/payments/links/export?state=paid")->assertOk()->streamedContent();
    [$head, $row] = array_map(fn (string $l) => str_getcsv($l, escape: ''), array_slice(explode("\n", trim($csv, "\xEF\xBB\xBF\n")), 0, 2));
    expect(array_combine($head, $row))->toMatchArray(['valor' => '150000.00', 'recibido' => '100000.00', 'devuelto' => '50000.00']);
});
