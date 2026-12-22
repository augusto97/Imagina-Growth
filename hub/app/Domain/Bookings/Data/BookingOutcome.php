<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Data;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Payments\Models\PaymentLink;

/** En qué quedó lo que se pidió a `ScheduleAppointment` (0.79.0): una cita agendada (`booked`) o una hora apartada que espera el pago (`held`). */
final readonly class BookingOutcome
{
    /** @param 'booked'|'held' $kind */
    private function __construct(
        public string $kind,
        public ?Appointment $appointment = null,
        public ?BookingHold $hold = null,
        public ?PaymentLink $link = null,
        public ?string $sentVia = null,
    ) {}

    /** Quedó agendada: trae la cita. */
    public static function booked(Appointment $appointment): self
    {
        return new self('booked', appointment: $appointment);
    }

    /**
     * Quedó apartada: trae el apartado y el enlace para pagarla.
     *
     * @param  'chat'|'email'|null  $sentVia  por dónde se le mandó el enlace; null: no salió, hay que dárselo
     */
    public static function held(BookingHold $hold, PaymentLink $link, ?string $sentVia = null): self
    {
        return new self('held', hold: $hold, link: $link, sentVia: $sentVia);
    }

    /** El token de `/p/{clave}/cita/{token}`: el mismo mientras espera el pago y cuando ya es cita. */
    public function manageToken(): string
    {
        return (string) ($this->appointment->manage_token ?? $this->hold?->manage_token);
    }
}
