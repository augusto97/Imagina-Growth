<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Chat;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Runners\Own\OwnRunner;
use Carbon\CarbonImmutable;

/**
 * Lo común de cancelar y mover una cita cuando no lo confirma el cliente con un toque (0.90.0): la hace la IA o la autoriza el equipo.
 * La cita es siempre del contacto del chat, y si cambió desde que se pidió, no se toca: se dice qué cambió.
 */
abstract class AppointmentRunner extends OwnRunner
{
    public function system(AgentAction $action): string
    {
        return (string) __('tu agenda');
    }

    /** @return array<string, mixed> cuál es y a qué hora estaba cuando se pidió */
    protected static function about(Appointment $appointment, ?BookingService $service): array
    {
        return ['appointment' => $appointment->id, 'service' => $service !== null ? $service->name : (string) __('Cita'), 'starts_at' => CarbonImmutable::instance($appointment->starts_at)->utc()->format('Y-m-d\TH:i:s\Z')];
    }

    protected static function appointment(ActionCall $call): ?Appointment
    {
        return $call->contact === null ? null : Appointment::query()->where('contact_id', $call->contact->id)->find(self::str($call, 'appointment'));
    }

    /** Por qué esa cita ya no se puede tocar; null si sigue como cuando se pidió. */
    protected static function changedSince(ActionCall $call, ?Appointment $appointment): ?string
    {
        return match (true) {
            $appointment === null => (string) __('Esa cita ya no existe.'),
            $appointment->status === 'cancelled' => (string) __('Esa cita ya está cancelada.'),
            ! $appointment->isActive() || $appointment->starts_at->isPast() => (string) __('Esa cita ya pasó.'),
            ! CarbonImmutable::instance($appointment->starts_at)->equalTo(self::startsAt($call)) => (string) __('Esa cita cambió de hora después de que la IA lo pidió: ahora es el :when.',
                ['when' => ChatSlots::when(self::workspace(), CarbonImmutable::instance($appointment->starts_at))]),
            default => null,
        };
    }

    protected static function startsAt(ActionCall $call): CarbonImmutable
    {
        return CarbonImmutable::parse(self::str($call, 'starts_at'));
    }

    /** @return array{key: string, label: string, type: string, options: list<string>, value: mixed, text: string, required: bool, editable: bool} */
    protected static function serviceField(ActionCall $call): array
    {
        return self::field('service', (string) __('Servicio'), self::str($call, 'service'));
    }
}
