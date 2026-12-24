<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Watches;

use App\Domain\Bookings\Console\BookingTickCommand;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Support\AppointmentEvents;
use App\Domain\Bookings\Support\BookingNoticeSetup;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Flows\Graph\Durations;
use App\Domain\Flows\Watches\WatchedMoment;
use App\Domain\Flows\Watches\WatchWords;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Una cita que sigue sin confirmar cuando falta poco (0.93.0): `booked` o `rescheduled`. Una pagada nace confirmada y no entra.
 *
 * A quien agendó (o cambió la hora) cuando ya faltaba menos no se le pide confirmar: lo acaba de hacer. Cuenta el mismo rato que los
 * recordatorios (`BookingTickCommand::JUST_TOLD_MIN`).
 */
final class AppointmentUnconfirmed implements WatchedMoment
{
    public const KEY = 'appointment_unconfirmed';

    /** Los estados que esperan la confirmación de la persona. */
    private const PENDING = ['booked', 'rescheduled'];

    public function key(): string
    {
        return self::KEY;
    }

    public function subject(): string
    {
        return 'appointment';
    }

    public function direction(): string
    {
        return self::BEFORE;
    }

    public function span(): array
    {
        return ['units' => ['hours', 'days'], 'min' => 3600, 'max' => 14 * 86400, 'value' => 24, 'unit' => 'hours'];
    }

    public function businessHours(): bool
    {
        return false;
    }

    public function available(Workspace $workspace): bool
    {
        return BookingService::query()->exists();
    }

    /** `services`: solo las citas de esos servicios; vacío, todas. */
    public function settings(Workspace $workspace, array $raw, array &$errors): array
    {
        $services = [];
        foreach ((array) ($raw['services'] ?? []) as $id) {
            $service = is_string($id) ? BookingService::findByPublicId($id) : null;
            if ($service === null) {
                $errors['services'] = __('Uno de los servicios que elegiste ya no existe.');

                continue;
            }
            $services[] = $service->publicId();
        }
        sort($services);

        return ['services' => array_values(array_unique($services))];
    }

    public function choices(Workspace $workspace): array
    {
        return ['services' => array_values(BookingService::query()->orderBy('name')->get(['id', 'name'])->map(fn (BookingService $s): array => ['value' => $s->publicId(), 'label' => $s->name])->all())];
    }

    public function alongside(Workspace $workspace): array
    {
        $hours = array_reverse(BookingSettings::reminderHours($workspace));
        if ($hours === [] || in_array('nothing_reaches', BookingNoticeSetup::for($workspace)['fixes'], true)) {
            return [];
        }
        $before = WatchWords::list(array_map(fn (int $h): string => Durations::words(Durations::of($h * 3600)), $hours), (string) __('y'));

        return [['text' => __('La agenda ya le recuerda la cita a cada persona :time antes.', ['time' => $before]), 'action' => __('Ver los recordatorios'), 'path' => 'agenda?pestana=pagina']];
    }

    public function data(): array
    {
        return ['cita'];
    }

    public function like(): string
    {
        return 'appointment.booked';
    }

    public function waiting(Workspace $workspace, array $settings, ?array $only = null): Builder
    {
        $query = DB::table('appointments')->where('appointments.workspace_id', $workspace->id)
            ->whereIn('appointments.status', self::PENDING)->where('appointments.starts_at', '>', now());
        $services = array_values(array_filter((array) ($settings['services'] ?? []), is_string(...)));
        if ($services !== []) {
            $query->whereIn('appointments.service_id', array_values(array_filter(array_map(fn (string $id): ?string => PrefixedId::decode(BookingService::ID_PREFIX, $id), $services))));
        }
        if ($only !== null) {
            $query->whereIn('appointments.id', $only);
        }
        // `reminders.rescheduled` lo escribe `ChangeAppointment` en UTC (`toIso8601String`).
        $moved = "STR_TO_DATE(LEFT(JSON_UNQUOTE(JSON_EXTRACT(appointments.reminders, '$.rescheduled')), 19), '%Y-%m-%dT%H:%i:%s')";

        return $query->select(['appointments.id as thing_id', 'appointments.contact_id', 'appointments.starts_at as since'])
            ->selectRaw("DATE_ADD(GREATEST(appointments.created_at, COALESCE({$moved}, appointments.created_at)), INTERVAL ? MINUTE) AS born", [BookingTickCommand::JUST_TOLD_MIN])
            ->selectRaw('? AS site_id', [BookingSettings::site($workspace)?->id]);
    }

    public function props(Workspace $workspace, array $ids): array
    {
        $appointments = Appointment::query()->whereKey($ids)->get();
        $services = BookingService::query()->whereKey($appointments->pluck('service_id')->unique()->all())->get()->keyBy('id');
        $out = [];
        foreach ($appointments as $appointment) {
            $service = $services->get($appointment->service_id);
            if ($service !== null) {
                $out[$appointment->id] = AppointmentEvents::props($appointment, $service);
            }
        }

        return $out;
    }

    public function words(string $time): string
    {
        return __('una cita siga sin confirmar a :time de empezar', ['time' => $time]);
    }

    public function why(string $time): string
    {
        return __('A :time de la cita, seguía sin confirmar', ['time' => $time]);
    }

    public function ended(Workspace $workspace, string $thing, CarbonImmutable $since): ?array
    {
        $row = DB::table('appointments')->where('workspace_id', $workspace->id)->where('id', $thing)->first(['status', 'starts_at']);
        if ($row === null) {
            return null;
        }

        return match (true) {
            $row->status === 'cancelled' => ['appointment_cancelled', null],
            $row->status === 'confirmed' => ['confirmed', null],
            (string) $row->starts_at !== $since->utc()->toDateTimeString() => ['appointment_moved', null],
            default => ['started', (string) $row->starts_at],
        };
    }
}
