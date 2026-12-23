<?php

use App\Domain\Bookings\Balance\ChargeBalance;
use App\Domain\Bookings\Balance\RecordBalancePayment;
use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

require_once __DIR__.'/PaidBookingFixtures.php';

/*
 * Ayudas de las pruebas de anticipos (0.82.0). Todas llevan el prefijo `balance`. El servicio vale $80.000 y se reserva con el
 * 30% ($24.000): faltan $56.000.
 */

/** Un negocio con ese servicio, su horario, Ana y el equipo. Es el lunes 4 de enero de 2027 a las 8 de la mañana. */
function balanceSetup($test, array $service = []): void
{
    $test->useIngestInfrastructure();
    Queue::fake([SyncAppointmentCalendar::class, DeliverTeamNotice::class]);
    Sleep::fake(syncWithCarbon: true);
    $test->travelTo(CarbonImmutable::parse('2027-01-04 08:00', 'America/Bogota'));
    $test->owner = $test->userWith2fa();
    $test->ws = $test->workspaceFor($test->owner);
    $test->connectedSite($test->ws);
    $test->mailer = FakeMessageDispatcher::install();
    $test->chat = paidMessages();
    paidSetup($test, $service + ['deposit_type' => 'percent', 'deposit_value' => '30', 'refund_hours' => 24]);
    bookingHours($test->ws, start: '09:00', end: '17:00');
    $test->ana = bookingContact($test->ws);
    $test->at = CarbonImmutable::parse('2027-01-06 15:00', 'America/Bogota');
    $test->base = "/api/w/{$test->ws->publicId()}/bookings";
    $test->marketing = $test->addMember($test->ws, WorkspaceRole::Marketing);
}

/** Una cita que se reservó pagando el anticipo. */
function balanceBooked($test, ?CarbonImmutable $at = null, string $id = '9001', array $request = []): Appointment
{
    $held = paidBook($test, $test->ana, $at ?? $test->at, $request);
    paidPay($test, $held->link, $id);

    return bookingIn($test->ws, fn () => Appointment::query()->findOrFail($held->hold->id));
}

/** El enlace de lo que falta. */
function balanceLink($test, Appointment $a): PaymentLink
{
    return bookingIn($test->ws, fn () => app(ChargeBalance::class)->handle($test->ws, $a, $test->marketing->id));
}

/** «Ya lo pagó aquí». */
function balanceCash($test, Appointment $a, string $amount, ?string $clientId = null): PaymentLink
{
    return bookingIn($test->ws, fn () => app(RecordBalancePayment::class)->handle($test->ws, $a, $amount, 'cash', null, $test->marketing->id, $clientId));
}

/** @return array{status: string, payment_status: string|null, price: string|null, total: string|null, balance_due: string, balance_paid: string} */
function balanceOf(Appointment $a): array
{
    return $a->refresh()->only(['status', 'payment_status', 'price', 'total', 'balance_due', 'balance_paid']);
}

/** Lo que la cita debería decir de su dinero. */
function balanceIs(string $due, string $paid, string $payment = 'paid', string $status = 'confirmed'): array
{
    return ['status' => $status, 'payment_status' => $payment, 'price' => '24000.00', 'total' => '80000.00', 'balance_due' => $due, 'balance_paid' => $paid];
}

function balanceLead($test): Lead
{
    return bookingIn($test->ws, fn () => Lead::query()->sole());
}

/** @return list<string> lo que se le avisó al equipo */
function balanceNotices($test, string $kind = ''): array
{
    return Queue::pushed(DeliverTeamNotice::class)->map(fn ($j) => $j->notice)->filter(fn (array $n) => str_starts_with((string) $n['kind'], $kind))
        ->map(fn (array $n) => $n['title'].' '.$n['body'])->values()->all();
}
