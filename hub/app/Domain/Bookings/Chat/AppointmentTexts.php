<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Chat;

use App\Domain\Bookings\Holds\RefundPolicy;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Packages\PackageReturn;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Lo que se le dice al cliente en el chat cuando su cita se cancela o se mueve: lo mismo si tocó la opción (`ChatBookingReply`), si lo
 * hizo la IA o si lo autorizó el equipo (0.90.0, `CancelAppointmentRunner` y `MoveAppointmentRunner`).
 */
final class AppointmentTexts
{
    /** Qué pasa con el pago, o con la sesión de su paquete (0.83.0), si cancela ahora; null si la cita no está pagada. */
    public static function ifCancels(Appointment $appointment, ?BookingService $service): ?string
    {
        if (! RefundPolicy::paid($appointment)) {
            return PackageReturn::before($appointment);
        }

        return (string) match (true) {
            RefundPolicy::onCancel($appointment, $service) => __('Te devolvemos :amount.', ['amount' => ChatSlots::money(RefundPolicy::pending($appointment), $appointment->currency)]),
            $service?->refund_hours === null => __('El pago no se devuelve.'),
            default => __('Faltan menos de :hours horas: el pago no se devuelve.', ['hours' => $service->refund_hours]),
        };
    }

    /** Ya se canceló: cuál era y en qué quedó su pago o su sesión. */
    public static function cancelled(Workspace $workspace, Appointment $appointment, ?BookingService $service): string
    {
        return __('Listo, cancelamos tu cita de :service del :when.', [
            'service' => $service !== null ? $service->name : __('tu servicio'),
            'when' => ChatSlots::when($workspace, CarbonImmutable::instance($appointment->starts_at)),
        ]).' '.(self::payment($appointment, $service) ?? __('Si quieres agendar otra, escríbenos por aquí.'));
    }

    /** En qué quedó lo que había pagado; null si no había nada. Lo decidió la agenda al cancelar (0.79.0): aquí solo se dice. */
    public static function payment(Appointment $appointment, ?BookingService $service): ?string
    {
        return $appointment->payment_status === 'package' ? (string) PackageReturn::after($appointment) : RefundPolicy::told($appointment, $service);
    }

    /** Ya se movió, con el lugar y cómo cambiarla otra vez. */
    public static function moved(Workspace $workspace, Appointment $appointment, BookingService $service): string
    {
        return __('¡Listo! Movimos tu cita.').' '.ChatSlots::details($workspace, $service, $appointment);
    }
}
