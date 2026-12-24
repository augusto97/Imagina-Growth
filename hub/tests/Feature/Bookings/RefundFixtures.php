<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Bookings\Holds\RefundPolicy;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Models\AuditLog;
use Carbon\CarbonImmutable;

require_once __DIR__.'/BalanceFixtures.php';

/*
 * Ayudas de las pruebas de devolver solo una parte de una cita cancelada (0.85.0). Todas llevan el prefijo `penalty`. La cita vale $80.000.
 */

/** Una cita de $80.000 pagada completa (pago 9001), todavía en pie. */
function penaltyPaid($test, array $request = []): Appointment
{
    balanceSetup($test, ['deposit_type' => 'full', 'deposit_value' => null]);

    return balanceBooked($test, request: $request);
}

/** La misma, en tres pagos: el anticipo de $24.000 (9001), $20.000 en el negocio y $36.000 con el enlace (9002). */
function penaltyPaidInThree($test, array $request = []): Appointment
{
    balanceSetup($test);
    $a = balanceBooked($test, request: $request);
    $test->travel(1)->minutes();
    balanceCash($test, $a, '20000');
    $test->travel(1)->minutes();
    paidPay($test, balanceLink($test, $a), '9002');

    return $a->refresh();
}

/** La cancela el negocio; `$body` es lo que respondió a «¿Le devuelves el pago?». Sin nada, todo: queda «por devolver». */
function penaltyCancel($test, Appointment $a, array $body = []): Appointment
{
    $test->actingAs($test->owner)->postJson("{$test->base}/appointments/{$a->publicId()}/cancel", $body)->assertOk()->assertJsonPath('payment_status', 'refund_due');

    return $a->refresh();
}

function penaltyFull($test, array $request = []): Appointment
{
    return penaltyCancel($test, penaltyPaid($test, $request));
}

function penaltySplit($test, array $request = []): Appointment
{
    return penaltyCancel($test, penaltyPaidInThree($test, $request));
}

/** «Ya la devolví», como lo pide el panel. */
function penaltyMark($test, Appointment $a, array $body = [], $user = null)
{
    return $test->actingAs($user ?? $test->owner)->postJson("{$test->base}/appointments/{$a->publicId()}/refunded", $body);
}

/** Lo devuelto de ese pago en Mercado Pago, en total, y su aviso, que llega sin sesión. */
function penaltyNotice($test, string $id, float $total): void
{
    app('auth')->forgetGuards();
    $test->mp->payments[$id]['transaction_amount_refunded'] = $total;
    if ($total >= $test->mp->payments[$id]['transaction_amount']) {
        $test->mp->payments[$id]['status'] = 'refunded';
    }
    paidNotify($test, $id)->assertOk();
}

/** @return array<string, array{0: string, 1: string|null, 2: string|null}> cada pago por su número: cómo está, lo que queda y lo devuelto a medias */
function penaltyPayments($test): array
{
    return bookingIn($test->ws, fn () => PaymentLink::query()->whereIn('status', ['paid', 'refunded'])->orderBy('paid_at')->orderBy('id')->get()
        ->mapWithKeys(fn (PaymentLink $l) => [$l->provider === PaymentLink::MANUAL ? 'aquí' : (string) $l->provider_payment_id => [$l->status, $l->paid_amount, $l->refunded_amount]])->all());
}

/** Lo que suman las ventas del negocio. */
function penaltySales($test): string
{
    return app(MoneyGenerated::class)->forWorkspace($test->ws, CarbonImmutable::now()->startOfMonth(), CarbonImmutable::now()->addDay())['store_total'];
}

/** @return list<array<string, mixed>> lo que quedó anotado cada vez que se marcó */
function penaltyAudits($test): array
{
    return bookingIn($test->ws, fn () => AuditLog::query()->where('action', 'appointment.refunded')->orderBy('id')->get()->map(fn (AuditLog $l) => ['user' => $l->user_id] + (array) $l->changes)->all());
}

/** @return array{0: string|null, 1: string, 2: string} en qué va el pago de la cita, lo que ya se le devolvió y lo que queda cobrado */
function penaltyOf($test, Appointment $a): array
{
    return bookingIn($test->ws, fn () => [$a->refresh()->payment_status, RefundPolicy::returned($a), RefundPolicy::left($a)]);
}

function penaltyTold($test, Appointment $a): ?string
{
    return bookingIn($test->ws, fn () => RefundPolicy::told($a->refresh(), $test->service));
}

/** Lo que falta por devolverle. */
function penaltyDue($test, Appointment $a): string
{
    return bookingIn($test->ws, fn () => RefundPolicy::pending($a->refresh()));
}

/** @return array{0: int, 1: string|null, 2: list<array{0: string, 1: string|null, 2: string}>} «Por devolver» en «Cobros»: cuántos, cuánto suman y, de cada pago, su número, cuánto hay que devolver y cuánto queda cobrado */
function penaltyCharges($test, string $query = ''): array
{
    $res = $test->actingAs($test->owner)->getJson("/api/w/{$test->ws->publicId()}/payments/links?state=refund_due{$query}")->assertOk();
    $rows = array_map(fn (array $r) => [$r['payment_id'] ?? 'aquí', $r['refund_amount'], $r['paid_amount']], $res->json('data'));

    return [$res->json('totals.refund_due.count'), $res->json('totals.refund_due.amounts.0.amount'), $rows];
}
