<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Holds;

use App\Domain\Bookings\Balance\BalanceBook;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Payments\Models\PaymentLink;

/**
 * La cita que nace de una hora apartada y pagada (0.79.0): con el mismo `id` y el mismo token, así el enlace que ya tiene la
 * persona sirve y la clave primaria impide dos citas del mismo pago. Se llama dentro de `AgendaLock::run`, con la hora ya
 * revisada y el apartado bloqueado. Si pagó un anticipo (0.82.0), nace con el precio completo y lo que falta.
 */
final class PaidAppointment
{
    public static function create(BookingHold $hold): Appointment
    {
        $appointment = Appointment::query()->find($hold->id);
        if ($appointment === null) {
            // Pagar es confirmar: a la persona se le dice «confirmada» y nadie tiene que llamarla para preguntarle.
            $appointment = new Appointment([
                'workspace_id' => $hold->workspace_id, 'contact_id' => $hold->contact_id, 'service_id' => $hold->service_id, 'staff_id' => $hold->staff_id,
                'lead_id' => $hold->lead_id, 'starts_at' => $hold->starts_at, 'ends_at' => $hold->ends_at, 'status' => 'confirmed', 'channel' => $hold->channel,
                'manage_token' => $hold->manage_token, 'notes' => $hold->notes, 'answers' => $hold->answers, 'reminders' => [],
                'payment_status' => 'paid', 'price' => $hold->price, 'currency' => $hold->currency, 'payment_link_id' => $hold->payment_link_id, 'total' => $hold->total,
            ]);
            $appointment->forceFill(['id' => $hold->id, 'balance_due' => BalanceBook::owed($appointment),
                'refunded_amount' => PaymentLink::query()->whereKey($hold->payment_link_id)->value('refunded_amount')])->save(); // pudo esperar su hora (0.84.0)
        }
        // `finished_at` se guarda cuando sale todo lo que sigue (`FinishPaidHold`). `held_until` ya no ocupa nada: al día, la
        // reparación de `igr:bookings:holds` la encuentra aunque la hora se hubiera vencido hace semanas.
        $hold->forceFill(['status' => 'booked', 'finished_at' => null, 'held_until' => $hold->held_until->max(now())])->save();

        return $appointment;
    }
}
