<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Queries;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Las citas del calendario del panel (M18, 0.84.0): cuántas hay cada día, para el mes y los puntos del calendario chico, y las que ve cada
 * quien. Antes el mes traía todas, cortadas en 1.000: con 29 citas al día los últimos días salían vacíos sin decirlo.
 */
final class AgendaCalendar
{
    /** El rango más largo que se cuenta: seis semanas, con su margen. */
    public const MAX_DAYS = 62;

    /**
     * Quien no ve todos los contactos, solo las de las personas que ve (las mismas de Personas, 0.42.0).
     *
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @return Builder<T>
     */
    public static function visible(Builder $query): Builder
    {
        if (! Gate::allows('ws.viewAllContacts')) {
            $contacts = Contact::query();
            ContactAccess::scope($contacts);
            $query->whereIn('contact_id', $contacts->select('contacts.id'));
        }

        return $query;
    }

    /**
     * Cuántas citas y horas apartadas hay en cada día del negocio, según lo que se eligió ver. `busy` (hay algo que no se canceló) y
     * `statuses` (cuántas de cada estado) no miran los estados elegidos; `busy`, tampoco las personas ni los servicios.
     *
     * @param  int  $top  cuántas citas traer de cada día, las primeras; 0: ninguna
     * @return array{days: array<string, array{busy: bool, count: int, holds: int}>, statuses: array<string, int>, appointments: list<string>, held: list<string>}
     */
    public static function days(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to, AgendaFilters $filters, int $top): array
    {
        $zone = new DateTimeZone($workspace->timezone ?: 'America/Bogota');
        $days = [];
        $ids = ['count' => [], 'holds' => []];
        $statuses = array_fill_keys(array_keys(AgendaFilters::GROUPS), 0);
        foreach (['count' => self::visible(Appointment::query()), 'holds' => self::visible(BookingHold::query())->live()] as $kind => $query) {
            // Solo lo que hace falta para contar: un mes de una agenda grande son miles.
            $rows = $query->where('starts_at', '>=', $from)->where('starts_at', '<', $to)->orderBy('starts_at')->orderBy('id')
                ->toBase()->get(['id', 'starts_at', 'status', 'staff_id', 'service_id']);
            foreach ($rows as $row) {
                $day = (new DateTimeImmutable($row->starts_at.' UTC'))->setTimezone($zone)->format('Y-m-d');
                $days[$day] ??= ['busy' => false, 'count' => 0, 'holds' => 0];
                // Una hora apartada va con las que faltan por confirmar, como en el calendario.
                $group = $kind === 'holds' ? 'pending' : AgendaFilters::group((string) $row->status);
                $days[$day]['busy'] = $days[$day]['busy'] || $group !== 'cancelled';
                if (! $filters->allows($row->staff_id, (string) $row->service_id)) {
                    continue;
                }
                if ($kind === 'count') {
                    $statuses[$group] = ($statuses[$group] ?? 0) + 1;
                }
                if (! $filters->shows($group)) {
                    continue;
                }
                if (++$days[$day][$kind] <= $top) {
                    $ids[$kind][] = (string) $row->id;
                }
            }
        }
        ksort($days);

        return ['days' => $days, 'statuses' => $statuses, 'appointments' => $ids['count'], 'held' => $ids['holds']];
    }

    /**
     * Cuántas citas de cada estado hay en ese rango, con las personas y los servicios elegidos.
     *
     * @return array<string, int>
     */
    public static function statuses(CarbonImmutable $from, CarbonImmutable $to, AgendaFilters $filters): array
    {
        $out = array_fill_keys(array_keys(AgendaFilters::GROUPS), 0);
        $rows = $filters->apply(self::visible(Appointment::query()))->where('starts_at', '>=', $from)->where('starts_at', '<', $to)
            ->groupBy('status')->selectRaw('status, COUNT(*) AS n')->toBase()->pluck('n', 'status');
        foreach ($rows as $status => $n) {
            $group = AgendaFilters::group((string) $status);
            $out[$group] = ($out[$group] ?? 0) + (int) $n;
        }

        return $out;
    }

    /** @return array{held: int, unplaced: int, refund_due: int, balance: int} los pagos por resolver, de cualquier fecha (0.79.0) */
    public static function payments(): array
    {
        return [
            'held' => self::visible(BookingHold::query())->live()->count(),
            'unplaced' => self::visible(BookingHold::query())->where('status', 'unplaced')->count(),
            'refund_due' => self::visible(Appointment::query())->where('payment_status', 'refund_due')->count(),
            'balance' => self::visible(Appointment::query())->where('balance_due', '>', 0)->count(),
        ];
    }
}
