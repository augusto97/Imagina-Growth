<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Queries;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Bookings\Support\VisitOutcome;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Models\Flow;
use App\Domain\Surveys\Actions\NpsSurvey;
use App\Domain\Surveys\Models\SurveyDefinition;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Las citas que ya pasaron y nadie dijo si la persona llegó (0.94.0, docs/diseno/para-la-agencia.md §4): las que ve cada quien, de los
 * últimos `VisitOutcome::MARKABLE_DAYS` días. Sin eso no se sabe cuánto costó cada persona que llegó.
 */
final class UnmarkedVisits
{
    /** Cuántas se muestran a la vez: al marcarlas entran las que siguen. */
    public const SHOWN = 100;

    /** A quien tuvo su cita hace más de estos días no se le escribe al marcarla, salvo que lo pidan. */
    public const OLD_DAYS = 7;

    /** @return Builder<Appointment> */
    public static function query(Workspace $workspace): Builder
    {
        $now = CarbonImmutable::now()->utc();
        $query = AgendaCalendar::visible(Appointment::query())->where('appointments.ends_at', '>', $now->subDays(VisitOutcome::MARKABLE_DAYS));
        VisitOutcome::onlyUnmarked($query->getQuery(), $workspace->id, $now->format('Y-m-d H:i:s'));

        return $query;
    }

    public static function old(Appointment $appointment): bool
    {
        return CarbonImmutable::instance($appointment->ends_at)->isBefore(CarbonImmutable::now()->subDays(self::OLD_DAYS));
    }

    /** @return array{data: list<array<string, mixed>>, total: int, old_days: int, markable_days: int, sends: array{arrived: list<array{kind: string, name: string}>, missed: list<array{kind: string, name: string}>}} */
    public static function list(Workspace $workspace): array
    {
        $rows = self::query($workspace)->orderByDesc('starts_at')->orderByDesc('id')->limit(self::SHOWN)
            ->get(['id', 'contact_id', 'service_id', 'staff_id', 'starts_at', 'ends_at', 'status']);
        $contacts = Contact::query()->whereIn('id', $rows->pluck('contact_id')->unique()->all())->get(['id', 'workspace_id', 'first_name', 'last_name'])->keyBy('id');
        $services = BookingService::query()->whereIn('id', $rows->pluck('service_id')->unique()->all())->pluck('name', 'id');
        $staff = BookingStaff::query()->whereIn('id', $rows->pluck('staff_id')->filter()->unique()->all())->pluck('name', 'id');

        return [
            'data' => array_values($rows->map(fn (Appointment $a): array => [
                'id' => $a->publicId(), 'starts_at' => $a->starts_at->toIso8601ZuluString(),
                'contact' => ['id' => PrefixedId::encode(Contact::ID_PREFIX, $a->contact_id), 'name' => trim($contacts->get($a->contact_id)?->first_name.' '.$contacts->get($a->contact_id)?->last_name) ?: null],
                'service' => $services[$a->service_id] ?? null, 'staff' => $a->staff_id !== null ? ($staff[$a->staff_id] ?? null) : null,
                // La app la pasó sola a «No asistió»: el aviso de esa ya salió.
                'by_app' => $a->status === 'no_show', 'old' => self::old($a),
            ])->all()),
            'total' => $rows->count() < self::SHOWN ? $rows->count() : self::query($workspace)->count(),
            'old_days' => self::OLD_DAYS, 'markable_days' => VisitOutcome::MARKABLE_DAYS,
            'sends' => self::sends(),
        ];
    }

    /**
     * Lo que le sale a la persona al marcar su cita: las automatizaciones encendidas que empiezan con eso y las encuestas de después de una cita.
     *
     * @return array{arrived: list<array{kind: string, name: string}>, missed: list<array{kind: string, name: string}>}
     */
    public static function sends(): array
    {
        $out = ['arrived' => [], 'missed' => []];
        foreach (Flow::query()->where('status', Flow::ACTIVE)->orderBy('name')->get(['id', 'name', 'trigger']) as $flow) {
            $when = match ($flow->triggerEvent()) {
                'appointment.completed' => 'arrived', 'appointment.no_show' => 'missed', default => null,
            };
            if ($when !== null) {
                $out[$when][] = ['kind' => 'flow', 'name' => $flow->name];
            }
        }
        foreach (SurveyDefinition::query()->whereIn('kind', NpsSurvey::KINDS)->where('status', 'active')->orderBy('kind')->get() as $survey) {
            if (NpsSurvey::trigger($survey)['after'] === 'appointment') {
                $out['arrived'][] = ['kind' => 'survey', 'name' => $survey->kind];
            }
        }

        return $out;
    }
}
