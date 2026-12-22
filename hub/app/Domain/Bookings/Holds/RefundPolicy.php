<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Holds;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Commerce\Support\OrderActions;
use Carbon\CarbonImmutable;

/**
 * Si se devuelve el pago de una cita que cancela el cliente (0.79.0, docs/diseno/acciones-chat-citas-pago.md §8.5): con la
 * anticipación del servicio (`refund_hours`; null: no se devuelve). Si cancela el negocio, se devuelve salvo que diga que no.
 * La página y el chat lo dicen **antes** de cancelar con esta misma regla.
 */
final class RefundPolicy
{
    /** ¿Pagó y todavía no se le devuelve? */
    public static function paid(Appointment $appointment): bool
    {
        return $appointment->payment_status === 'paid';
    }

    /** ¿Se le devuelve si el cliente cancela ahora? */
    public static function onCancel(Appointment $appointment, ?BookingService $service): bool
    {
        $hours = $service?->refund_hours;

        return self::paid($appointment) && $hours !== null
            && CarbonImmutable::instance($appointment->starts_at)->subHours($hours)->greaterThanOrEqualTo(CarbonImmutable::now());
    }

    /** Lo que se le dice al cliente del pago de una cita que ya se canceló; null si no había pagado. */
    public static function told(Appointment $appointment, ?BookingService $service): ?string
    {
        $hours = $service?->refund_hours;
        $amount = OrderActions::money((string) $appointment->price, (string) $appointment->currency);

        $told = match (true) {
            $appointment->payment_status === 'refund_due' => __('Te devolvemos :amount; el equipo te confirma cuando salga.', ['amount' => $amount]),
            $appointment->payment_status === 'refunded' => __('Te devolvimos :amount.', ['amount' => $amount]),
            ! self::paid($appointment) => null,
            $hours !== null && $hours > 0 && ! self::onCancel($appointment, $service) => trans_choice('{1} Como faltaba menos de :count hora, el pago no se devuelve.|[2,*] Como faltaban menos de :count horas, el pago no se devuelve.', $hours, ['count' => $hours]),
            default => __('El pago no se devuelve.'),
        };

        return is_string($told) ? $told : null;
    }
}
