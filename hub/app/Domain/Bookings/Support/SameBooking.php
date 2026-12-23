<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Support;

use App\Domain\Bookings\Data\BookingRequest;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Support\Net\FormStamp;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * La cita que ya hizo este mismo pedido (0.84.0): un doble toque en «Agendar», o enviar otra vez el formulario porque la respuesta no
 * llegó, no la agenda dos veces ni vuelve a avisar. Es la misma si es la misma persona, el mismo servicio y la misma hora (y quien
 * atiende, si lo eligió).
 *
 * Lo que alguien escribe en la página no prueba quién es: ahí solo se le muestra la suya si viene del mismo formulario (`submission`,
 * el sello de `FormStamp`, único cada vez que se pinta la página). El equipo sí puede agendar a propósito dos a la misma hora: una
 * pareja con un solo teléfono.
 */
final class SameBooking
{
    public static function of(BookingService $service, CarbonImmutable $start, string $contactId, BookingRequest $request): ?Appointment
    {
        if ($request->identity === 'team') {
            return null;
        }

        return Appointment::query()->where('contact_id', $contactId)->where('service_id', $service->id)->where('starts_at', $start->utc()->startOfMinute())
            ->whereIn('status', Appointment::ACTIVE)->when($request->staffId !== null, fn ($q) => $q->where('staff_id', $request->staffId))->orderBy('id')->first();
    }

    /** ¿Se la podemos mostrar a quien la pide? */
    public static function proven(Appointment $same, BookingRequest $request): bool
    {
        $proof = self::proof($request);

        return $request->identity !== 'typed' || ($proof !== null && Cache::get(self::key($same->workspace_id, $proof)) === $same->id);
    }

    /** Se acaba de agendar con este pedido. */
    public static function remember(Appointment $appointment, BookingRequest $request): void
    {
        $proof = self::proof($request);
        if ($request->identity === 'typed' && $proof !== null) {
            Cache::put(self::key($appointment->workspace_id, $proof), $appointment->id, now()->addHours(FormStamp::MAX_HOURS));
        }
    }

    /** En el chat de la web tampoco se sabe quién es, pero sigue siendo el mismo chat. */
    private static function proof(BookingRequest $request): ?string
    {
        return $request->submission ?? $request->conversation?->id;
    }

    private static function key(string $workspaceId, string $proof): string
    {
        return 'igr-booking-sent:'.$workspaceId.':'.hash('sha256', $proof);
    }
}
