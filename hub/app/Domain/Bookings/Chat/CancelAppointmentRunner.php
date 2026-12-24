<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Chat;

use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Bookings\Holds\RefundPolicy;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Packages\PackageReturn;
use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use InvalidArgumentException;

/**
 * Cancelar una cita del cliente (0.90.0). Qué pasa con lo que pagó se decide **cuando lo pide**, con la anticipación de ese momento: si
 * el equipo tarda en responder, no lo paga el cliente. Quien autoriza lo ve antes de tocar «Hacerlo».
 */
final class CancelAppointmentRunner extends AppointmentRunner
{
    public function __construct(private readonly ChangeAppointment $change) {}

    public function type(): string
    {
        return OwnThings::type(OwnThings::CANCEL);
    }

    /** @return array<string, mixed> */
    public static function data(Appointment $appointment, ?BookingService $service): array
    {
        return self::about($appointment, $service) + self::consequence($appointment, $service);
    }

    public function summary(ActionCall $call): string
    {
        return (string) __('¿Confirmas que cancelamos tu cita de :service del :when?', ['service' => self::str($call, 'service'), 'when' => ChatSlots::when(self::workspace(), self::startsAt($call))]);
    }

    public function fields(ActionCall $call): array
    {
        $refund = $call->values['refund'] ?? null;
        $fields = [self::serviceField($call), self::field('starts_at', (string) __('Cita'), ChatSlots::when(self::workspace(), self::startsAt($call)))];
        if (is_bool($refund)) {
            $fields[] = isset($call->values['amount'])
                ? self::field('refund', (string) __('Lo que pagó'), $refund ? (string) __('Se le devuelve: :amount', ['amount' => ChatSlots::money(self::str($call, 'amount'), self::str($call, 'currency'))]) : (string) __('No se le devuelve'))
                : self::field('refund', (string) __('Su paquete'), $refund ? (string) __('Recupera la sesión') : (string) __('No recupera la sesión'));
        }

        return $fields;
    }

    public function cannot(ActionCall $call): ?string
    {
        $appointment = self::appointment($call);
        if (($why = self::changedSince($call, $appointment)) !== null || $appointment === null) {
            return $why;
        }
        // La anticipación cambia con las horas y vale la de cuando lo pidió. Lo que pagó, no: si es otro, se decide mirándolo.
        $now = self::consequence($appointment, self::service($appointment));

        return array_key_exists('refund', $now) !== array_key_exists('refund', $call->values) || ($now['amount'] ?? null) !== ($call->values['amount'] ?? null)
            ? (string) __('Lo que pagó por esa cita cambió después de que la IA lo pidió. Cancélala desde Agenda, donde decides si se lo devuelves.') : null;
    }

    public function run(ActionCall $call): ActionOutcome
    {
        $started = hrtime(true);
        $ms = fn (): int => intdiv(hrtime(true) - $started, 1_000_000);
        $appointment = self::appointment($call);
        if (($why = $this->cannot($call)) !== null || $appointment === null) {
            return ActionOutcome::failed('gone', $ms(), why: $why);
        }
        $refund = $call->values['refund'] ?? null;
        try {
            $this->change->cancel(self::workspace(), $appointment, 'contact', confirmedInChat: true, refund: is_bool($refund) ? $refund : null);
        } catch (InvalidArgumentException $e) {
            return ActionOutcome::failed('gone', $ms(), why: $e->getMessage());
        }
        $appointment = $appointment->fresh() ?? $appointment;
        $service = self::service($appointment);
        $payment = AppointmentTexts::payment($appointment, $service);

        return new ActionOutcome(true, null, $ms(), [(string) __('Servicio') => self::str($call, 'service'), (string) __('Cita') => ChatSlots::when(self::workspace(), self::startsAt($call))]
            + ($payment !== null ? [(string) __('Lo que pagó') => $payment] : []), left: ['say' => AppointmentTexts::cancelled(self::workspace(), $appointment, $service)]);
    }

    /**
     * Lo que recupera si cancela ahora: el dinero (`amount`) o la sesión de su paquete. Vacío si no había pagado.
     *
     * @return array{refund?: bool, amount?: string, currency?: string}
     */
    private static function consequence(Appointment $appointment, ?BookingService $service): array
    {
        return match (true) {
            RefundPolicy::paid($appointment) => ['refund' => RefundPolicy::onCancel($appointment, $service), 'amount' => RefundPolicy::pending($appointment), 'currency' => (string) $appointment->currency],
            $appointment->payment_status === 'package' => ['refund' => PackageReturn::onCancel($appointment, PackageReturn::purchase($appointment))],
            default => [],
        };
    }

    private static function service(Appointment $appointment): ?BookingService
    {
        return BookingService::query()->find($appointment->service_id);
    }
}
