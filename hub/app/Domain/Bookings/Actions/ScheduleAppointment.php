<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Actions;

use App\Domain\Bookings\Data\BookingOutcome;
use App\Domain\Bookings\Data\BookingRequest;
use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Exceptions\BookingNotAllowed;
use App\Domain\Bookings\Exceptions\PackageEmpty;
use App\Domain\Bookings\Exceptions\PaymentLinkFailed;
use App\Domain\Bookings\Holds\HoldSlot;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Packages\PackageLedger;
use App\Domain\Bookings\Rules\BookingDecision;
use App\Domain\Bookings\Rules\BookingRules;
use App\Domain\Bookings\Support\SameBooking;
use App\Domain\Bookings\Support\SlotTaken;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * **La** puerta para agendar (0.79.0, docs/diseno/acciones-chat-citas-pago.md §6.2): la página, el panel y el chat piden
 * aquí la cita y ninguna entrada nueva se salta las reglas del servicio (`tests/Feature/Bookings/BookingArchitectureTest.php`).
 * `BookingRules` decide si la persona puede y si paga antes; `BookAppointment` (la cita) y `HoldSlot` (la hora apartada con su
 * enlace) quedan internos.
 *
 * Quien tiene un paquete (0.83.0, docs/diseno/paquetes-sesiones.md §4) no paga: la cita gasta una sesión en la misma transacción que la
 * crea. Si alguien usó la última mientras tanto, se usa el siguiente paquete y, si no hay, la cita no queda (`package_used`).
 *
 * El mismo pedido dos veces es la misma cita (0.84.0, `SameBooking`): no la duplica, no la cobra y no avisa de nuevo.
 */
final class ScheduleAppointment
{
    /** Lo que se salta con «Agendar de todas formas»: la restricción, el máximo por persona y el vencimiento de su paquete (0.83.0). */
    private const SKIPPABLE = ['restricted', 'max_reached', 'package_expires'];

    public function __construct(
        private readonly BookingRules $rules,
        private readonly BookAppointment $book,
        private readonly HoldSlot $holds,
        private readonly PackageLedger $ledger,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * Agenda la cita (`booked`) o, si se paga antes, aparta la hora con su enlace de pago (`held`; el mensaje con el enlace ya
     * salió por el chat o por correo). Corre con el espacio de trabajo activo.
     *
     * @throws SlotTaken la hora se ocupó o no está disponible
     * @throws BookingNotAllowed esa persona no puede agendar ese servicio (`$e->decision->reason`)
     * @throws BookingBusy otra petición está agendando en ese momento
     * @throws PaymentLinkFailed la pasarela no creó el enlace de pago
     */
    public function handle(Workspace $ws, BookingService $service, CarbonImmutable $start, Contact $contact, BookingRequest $request): BookingOutcome
    {
        $same = $this->already($service, $start, $contact, $request);
        if ($same !== null) {
            return BookingOutcome::booked($same);
        }
        $decision = $this->rules->decide($ws, $service, $contact, $request->identity, $request->place());
        if ($request->waive || ! $request->usePackage) {
            $decision = $decision->otherwise ?? $decision;
        }
        $decision = $decision->at($start);
        $skipped = ! $decision->allowed && $request->skipRule && in_array($decision->reason, self::SKIPPABLE, true);
        $charges = $decision->payment === 'before' && ! $request->waive;
        if (! $decision->allowed && ! $skipped && ! ($request->waive && $decision->reason === 'payment_off')) {
            throw new BookingNotAllowed($decision);
        }
        // «Agendar de todas formas» no salta el cobro: la regla se detiene en lo primero que falla, así que se revisa aparte.
        if ($skipped && $charges && $this->rules->paymentProblem($ws, $service) !== null) {
            throw new BookingNotAllowed($decision->denied('payment_off'));
        }

        if ($charges) {
            $outcome = $this->holds->handle($ws, $service, $start, $contact, $request, $decision);
        } else {
            // Dos toques a la vez en un servicio con máximo: se vuelve a contar dentro del candado.
            $package = $decision->payment === 'package';
            $guard = function () use ($service, $contact, $request, $decision, $package): void {
                if (! $request->skipRule && ! ($package && $service->max_per_contact_days === null) && $this->rules->reachedMax($service, $contact)) {
                    throw new BookingNotAllowed($decision->denied('max_reached'));
                }
            };
            $outcome = BookingOutcome::booked($this->book->handle($ws, $service, $start, $request->staffId, $contact->id, $request->channel, $request->notes, $request->source,
                $request->siteId, $request->confirmedInChat, $request->answers, team: $request->teamSlots, otherTime: $request->otherTime, guard: $guard,
                payment: match ($decision->payment) {
                    'none', 'package' => [],
                    default => ['payment_status' => 'waived', 'price' => $service->price, 'currency' => strtoupper((string) ($ws->currency ?: 'COP'))],
                },
                created: function (Appointment $appointment) use ($package, $decision, $request): void {
                    if ($package) {
                        $this->spend($appointment, $decision, $request);
                    }
                    SameBooking::remember($appointment, $request);
                }, already: fn () => $this->already($service, $start, $contact, $request)));
        }
        $subject = $outcome->appointment ?? $outcome->hold;
        if ($skipped) {
            $this->audit->handle('appointment.rule_skipped', $subject, ['service' => $service->publicId(), 'reason' => $decision->reason], $ws->id, null, $request->userId);
        }
        if ($request->waive && $decision->payment === 'before') {
            $this->audit->handle('appointment.payment_waived', $subject, ['service' => $service->publicId(), 'amount' => $decision->total ?? $decision->amount, 'currency' => $decision->currency,
                'why' => mb_substr((string) $request->waiveReason, 0, 200)], $ws->id, null, $request->userId);
        }

        return $outcome;
    }

    /**
     * La cita que ya hizo este mismo pedido (0.84.0, `SameBooking`), o null si es una nueva.
     *
     * @throws BookingNotAllowed esa persona ya tiene esa cita, pero quien escribe sus datos no probó ser ella
     */
    public function already(BookingService $service, CarbonImmutable $start, Contact $contact, BookingRequest $request): ?Appointment
    {
        $same = SameBooking::of($service, $start, $contact->id, $request);
        if ($same !== null && ! SameBooking::proven($same, $request)) {
            throw new BookingNotAllowed(new BookingDecision(allowed: false, reason: 'max_reached'));
        }

        return $same;
    }

    /** La sesión que gasta la cita que se acaba de crear, del primero de sus paquetes que la tenga. */
    private function spend(Appointment $appointment, BookingDecision $decision, BookingRequest $request): void
    {
        foreach ($decision->packages as $package) {
            try {
                $this->ledger->use($package, $appointment, $request->userId);
            } catch (PackageEmpty) {
                continue;
            }
            $appointment->forceFill(['payment_status' => 'package', 'package_purchase_id' => $package->id])->save();

            return;
        }
        throw new BookingNotAllowed($decision->denied('package_used'));
    }
}
