<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Actions;

use App\Domain\Bookings\Data\BookingOutcome;
use App\Domain\Bookings\Data\BookingRequest;
use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Exceptions\BookingNotAllowed;
use App\Domain\Bookings\Exceptions\PaymentLinkFailed;
use App\Domain\Bookings\Holds\HoldSlot;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Rules\BookingDecision;
use App\Domain\Bookings\Rules\BookingRules;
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
 */
final class ScheduleAppointment
{
    /** Lo que se salta con «Agendar de todas formas»: la restricción y el máximo por persona. */
    private const SKIPPABLE = ['restricted', 'max_reached'];

    public function __construct(
        private readonly BookingRules $rules,
        private readonly BookAppointment $book,
        private readonly HoldSlot $holds,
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
        $decision = $this->rules->decide($ws, $service, $contact, $request->identity, $request->place());
        $skipped = ! $decision->allowed && $request->skipRule && in_array($decision->reason, self::SKIPPABLE, true);
        $charges = $decision->payment === 'before' && ! $request->waive;
        if (! $decision->allowed && ! $skipped && ! ($request->waive && $decision->reason === 'payment_off')) {
            throw new BookingNotAllowed($decision);
        }
        // «Agendar de todas formas» no salta el cobro: la regla se detiene en lo primero que falla, así que se revisa aparte.
        if ($skipped && $charges && $this->rules->paymentProblem($ws, $service) !== null) {
            throw new BookingNotAllowed(new BookingDecision(false, 'payment_off', $decision->payment, $decision->amount, $decision->currency, $decision->holdMinutes));
        }

        if ($charges) {
            $outcome = $this->holds->handle($ws, $service, $start, $contact, $request, $decision);
        } else {
            // Dos toques a la vez en un servicio con máximo: se vuelve a contar dentro del candado.
            $guard = function () use ($service, $contact, $request, $decision): void {
                if (! $request->skipRule && $this->rules->reachedMax($service, $contact)) {
                    throw new BookingNotAllowed(new BookingDecision(false, 'max_reached', $decision->payment, $decision->amount, $decision->currency, $decision->holdMinutes));
                }
            };
            $outcome = BookingOutcome::booked($this->book->handle($ws, $service, $start, $request->staffId, $contact->id, $request->channel, $request->notes, $request->source,
                $request->siteId, $request->confirmedInChat, $request->answers, team: $request->teamSlots, otherTime: $request->otherTime, guard: $guard,
                payment: $decision->payment !== 'none' ? ['payment_status' => 'waived', 'price' => $service->price, 'currency' => strtoupper((string) ($ws->currency ?: 'COP'))] : []));
        }
        $subject = $outcome->appointment ?? $outcome->hold;
        if ($skipped) {
            $this->audit->handle('appointment.rule_skipped', $subject, ['service' => $service->publicId(), 'reason' => $decision->reason], $ws->id, null, $request->userId);
        }
        if ($request->waive && $decision->payment === 'before') {
            $this->audit->handle('appointment.payment_waived', $subject, ['service' => $service->publicId(), 'amount' => $decision->amount, 'currency' => $decision->currency,
                'why' => mb_substr((string) $request->waiveReason, 0, 200)], $ws->id, null, $request->userId);
        }

        return $outcome;
    }
}
