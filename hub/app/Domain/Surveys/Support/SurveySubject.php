<?php

declare(strict_types=1);

namespace App\Domain\Surveys\Support;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Surveys\Models\SurveyRequest;
use Illuminate\Support\Collection;

/** Por qué se le pregunta a la persona cuando no hay pedido (0.78.0): la cita cumplida o el lead ganado, y su servicio. */
final class SurveySubject
{
    /** Por qué ya no se le pregunta, o null si la cita sigue cumplida y el lead sigue ganado. */
    public static function gone(SurveyRequest $request): ?string
    {
        if ($request->appointment_id !== null && Appointment::query()->whereKey($request->appointment_id)->where('status', 'completed')->doesntExist()) {
            return 'appointment_not_completed';
        }
        if ($request->lead_id !== null && Lead::query()->whereKey($request->lead_id)->whereNotNull('won_at')->doesntExist()) {
            return 'lead_not_won';
        }

        return null;
    }

    public static function service(SurveyRequest $request): ?string
    {
        return self::services(new Collection([$request]))[$request->id] ?? null;
    }

    /**
     * El servicio de cada envío, en lote.
     *
     * @param  Collection<int, SurveyRequest>  $requests
     * @return array<string, string> id del envío → servicio
     */
    public static function services(Collection $requests): array
    {
        $appointments = Appointment::query()->whereIn('id', $requests->pluck('appointment_id')->filter()->unique()->all())->pluck('service_id', 'id');
        $names = BookingService::query()->whereIn('id', $appointments->unique()->all())->pluck('name', 'id');
        $leads = Lead::query()->whereIn('id', $requests->pluck('lead_id')->filter()->unique()->all())->pluck('service', 'id');
        $out = [];
        foreach ($requests as $request) {
            $service = $request->appointment_id !== null ? $names->get($appointments->get($request->appointment_id)) : $leads->get($request->lead_id);
            if (is_string($service) && $service !== '') {
                $out[$request->id] = $service;
            }
        }

        return $out;
    }
}
