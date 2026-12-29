<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http\Public;

use App\Domain\Agency\Domains\CustomDomains;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Bookings\Rules\BookingDecision;
use App\Domain\Bookings\Support\BookingImages;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Bookings\Support\SlotFinder;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\NumberStyle;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Lo que comparten la página de reservas (`BookingPageController`) y la de la cita (`BookingManageController`): el
 * calendario del mes con sus horas, la tarjeta del servicio, el logo y la portada, y los enlaces y fechas que viajan en la
 * dirección. Separado en la 0.79.0; corre con el espacio de trabajo activo.
 */
final class BookingPageParts
{
    /** «Con quien esté disponible» en `?persona=`. Se escribe (0.84.0): sin nada, al cambiar una cita manda quien ya la atiende. */
    public const ANYONE = 'cualquiera';

    public function __construct(private readonly SlotFinder $finder) {}

    /**
     * Con quién quiere la hora nueva quien cambia su cita (0.84.0): la persona que eligió en la lista o, si no la tocó, quien ya
     * lo atiende. Null: con quien esté disponible.
     *
     * @param  array<string, string>  $options
     */
    public static function chosenPerson(Request $request, array $options, ?string $keeper): ?BookingStaff
    {
        $picked = $request->query('persona');

        return match (true) {
            is_string($picked) && array_key_exists($picked, $options) => BookingStaff::findByPublicId($picked),
            $picked === self::ANYONE || $keeper === null => null,
            default => BookingStaff::query()->find($keeper),
        };
    }

    /**
     * Quién lo va a atender a esa hora: la persona que eligió o, con quien esté disponible, quien ya lo atiende si puede y si
     * no, otra. False: nadie puede.
     */
    public static function whoAt(SlotFinder $finder, Workspace $workspace, BookingService $service, CarbonImmutable $start, ?BookingStaff $chosen, ?string $keeper): string|null|false
    {
        foreach ($chosen !== null ? [$chosen->id] : array_unique([$keeper, null]) as $id) {
            $who = $finder->freeAt($workspace, $service, $start, $id);
            if ($who !== false) {
                return $who;
            }
        }

        return false;
    }

    /**
     * Lo que llevan los enlaces con lo que eligió en «¿Con quién?». Vacío si no hay lista o si no hay una persona de antes.
     *
     * @param  array<string, string>  $options
     * @return list<array{0: string, 1: string}>
     */
    public static function choice(array $options, ?BookingStaff $chosen, ?string $keeper): array
    {
        return $options === [] || ($chosen === null && $keeper === null) ? [] : [['persona', $chosen?->publicId() ?? self::ANYONE]];
    }

    /**
     * Quién lo va a atender, para mostrarlo antes de confirmar. Si no es la persona de antes, se dice con un texto: la página
     * seguía diciendo «Con Laura» y la cita quedaba con otra persona.
     *
     * @param  bool  $paid  un pago que se quedó sin su hora: todavía no hay cita
     * @return array{who: string|null, whoText?: string, staffName?: string}
     */
    public static function attends(?string $id, ?string $before, bool $paid = false): array
    {
        $people = BookingStaff::query()->whereIn('id', array_filter([$id, $before]))->get()->keyBy('id');
        $person = $people->get((string) $id);
        if ($person === null || $id === $before) {
            return ['who' => $person?->publicId()];
        }
        $old = $people->get((string) $before)?->name;
        $names = ['name' => $person->name, 'old' => $old];

        return ['who' => $person->publicId(), 'staffName' => $person->name, 'whoText' => match (true) {
            $old === null => __('Te atiende :name.', $names),
            $paid => __('Te atiende :name. Habías elegido una hora con :old.', $names),
            default => __('Te atiende :name. Tu cita de ahora es con :old.', $names),
        }];
    }

    /**
     * El calendario del mes (`mes`, o el del día `dia`; sin ninguno, el primero con horarios libres) y las horas
     * del día elegido. Cada día y cada hora son enlaces: funciona sin JavaScript.
     *
     * @param  array<string, string>  $staffOptions
     * @param  list<array{0: string, 1: string}>  $carry
     * @param  CarbonImmutable|null  $after  solo horas después de este momento: las que empiezan antes de que se acabe el tiempo para pagar no se pueden apartar (0.79.0)
     * @param  CarbonImmutable|null  $until  solo horas hasta este momento: la cita de un paquete no puede quedar después de que vence (0.83.0)
     * @param  string|null  $tooLate  lo que se dice si por eso no queda ninguna
     * @return array<string, mixed>
     */
    public function picker(Request $request, Workspace $workspace, BookingService $service, ?BookingStaff $staff, array $staffOptions, string $selfUrl, array $carry, ?Appointment $moving = null,
        ?CarbonImmutable $after = null, ?CarbonImmutable $until = null, ?string $tooLate = null): array
    {
        $tz = $workspace->timezone ?: 'America/Bogota';
        $today = CarbonImmutable::now($tz)->startOfDay();
        $latest = CarbonImmutable::now($tz)->addDays($service->max_days_ahead)->startOfDay();
        $cut = $until !== null && $until->lessThan($latest->endOfDay());
        $latest = $cut ? $until->setTimezone($tz)->startOfDay()->max($today) : $latest;
        $wantedDay = self::date($request->query('dia'), $tz);
        $month = self::month($request->query('mes'), $tz) ?? $wantedDay?->startOfMonth() ?? self::date($request->query('desde'), $tz)?->startOfMonth();
        $auto = $month === null;
        $month = ($month ?? $today->startOfMonth())->max($today->startOfMonth())->min($latest->startOfMonth());
        $persona = $staff !== null && count($staffOptions) > 1 ? $staff->publicId() : null;

        $finder = $moving !== null ? $this->finder->ignoring($moving) : $this->finder;
        $starts = $this->monthStarts($finder, $workspace, $service, $month, $today, $latest, $staff?->id, $after, $until);
        if ($auto && $starts === [] && $month->addMonth()->lessThanOrEqualTo($latest)) {
            // Sin mes pedido y sin horarios en lo que queda de este: abre el siguiente.
            $month = $month->addMonth();
            $starts = $this->monthStarts($finder, $workspace, $service, $month, $today, $latest, $staff?->id, $after, $until);
        }

        $zone = new DateTimeZone($tz);
        $days = [];
        foreach ($starts as $at) {
            $local = (new DateTimeImmutable('@'.$at))->setTimezone($zone);
            $days[$local->format('Y-m-d')][] = ['value' => gmdate('Y-m-d\TH:i:s\Z', $at), 'label' => $local->format('g:i a'), 'period' => self::period((int) $local->format('G'))];
        }
        $selected = $wantedDay !== null && isset($days[$wantedDay->format('Y-m-d')]) ? $wantedDay->format('Y-m-d') : (array_key_first($days) ?? null);
        $link = fn (array $params) => $selfUrl.self::query($carry, $params + ($persona !== null ? ['persona' => $persona] : []));

        $weeks = [];
        $cursor = $month->startOfWeek(CarbonImmutable::MONDAY);
        $last = $month->endOfMonth()->endOfWeek(CarbonImmutable::SUNDAY);
        while ($cursor->lessThanOrEqualTo($last)) {
            $week = [];
            for ($i = 0; $i < 7; $i++) {
                $date = $cursor->format('Y-m-d');
                $count = isset($days[$date]) ? count($days[$date]) : 0;
                $week[] = [
                    'date' => $date, 'number' => $cursor->format('j'), 'in' => $cursor->month === $month->month, 'count' => $count,
                    'today' => $cursor->equalTo($today), 'selected' => $date === $selected,
                    'label' => Str::ucfirst(PublicBooking::day($cursor, $tz)),
                    'url' => $count > 0 ? $link(['mes' => $month->format('Y-m'), 'dia' => $date]) : null,
                ];
                $cursor = $cursor->addDay();
            }
            $weeks[] = $week;
        }
        $prev = $month->subMonth();
        $next = $month->addMonth();
        $selectedLabel = $selected !== null ? Str::ucfirst(PublicBooking::day(CarbonImmutable::parse($selected, $tz), $tz)) : null;
        $times = [];
        foreach ($selected !== null ? $days[$selected] : [] as $slot) {
            $times[$slot['period']][] = $slot + ['full' => $selectedLabel.' · '.$slot['label'], 'url' => $link(['mes' => $month->format('Y-m'), 'dia' => $selected, 'hora' => $slot['value']])];
        }

        return [
            'monthLabel' => Str::ucfirst(PublicBooking::es($month)->isoFormat('MMMM [de] YYYY')),
            'weekdays' => array_map(fn (int $d) => Str::ucfirst(rtrim(PublicBooking::es($month->startOfWeek(CarbonImmutable::MONDAY)->addDays($d))->isoFormat('ddd'), '.')), range(0, 6)),
            'weeks' => $weeks,
            'prevUrl' => $prev->greaterThanOrEqualTo($today->startOfMonth()) ? $link(['mes' => $prev->format('Y-m')]) : null,
            'nextUrl' => $next->lessThanOrEqualTo($latest) ? $link(['mes' => $next->format('Y-m')]) : null,
            'selectedDay' => $selected,
            'selectedDayLabel' => $selectedLabel,
            'times' => $times,
            'monthEmpty' => $days === [],
            // No queda ninguna hora, ni en este mes ni en los que siguen, porque su paquete vence antes (0.83.0).
            'tooLate' => $cut && $days === [] && $month->addMonth()->greaterThan($latest) ? $tooLate : null,
            // Esa persona no tiene ninguna hora este mes: se ofrecen las de los demás (0.84.0).
            'othersUrl' => $days === [] && $persona !== null ? $link(['persona' => self::ANYONE, 'mes' => $month->format('Y-m')]) : null,
            'staffOptions' => $staffOptions,
            'persona' => $persona,
            'selfUrl' => $selfUrl,
            'monthValue' => $month->format('Y-m'),
        ];
    }

    /** @return list<int> cuándo empiezan las horas libres del mes, en segundos */
    private function monthStarts(SlotFinder $finder, Workspace $workspace, BookingService $service, CarbonImmutable $month, CarbonImmutable $today, CarbonImmutable $latest, ?string $staffId, ?CarbonImmutable $after, ?CarbonImmutable $until): array
    {
        $from = $month->max($today);
        $to = $month->endOfMonth()->startOfDay()->min($latest);
        if ($to->lessThan($from)) {
            return [];
        }

        return array_values(array_filter($finder->starts($workspace, $service, $from, (int) $from->diffInDays($to) + 1, $staffId),
            fn (int $at) => ($after === null || $at > $after->getTimestamp()) && ($until === null || $at <= $until->getTimestamp())));
    }

    /**
     * Lo que la página dice del servicio, según lo que el negocio quiere mostrar.
     *
     * @param  array<string, mixed>  $settings
     * @param  BookingDecision|null  $decision  si se paga al agendar (0.79.0); null: solo se muestra el precio
     * @return array<string, mixed>
     */
    public function serviceCard(Workspace $workspace, BookingService $service, array $settings, ?BookingDecision $decision = null): array
    {
        return [
            'name' => $service->name, 'description' => $service->description,
            'duration' => $settings['show_duration'] ? $service->duration_min : null,
            'price' => self::price($workspace, $service, $settings, $decision),
            'location' => Str::ucfirst((string) __('booking.location.'.$service->location)), 'location_kind' => $service->location,
            'location_detail' => $service->publicLocationDetail(),
            'color' => $service->color,
        ];
    }

    /**
     * El precio como lo lee la persona. El de una cita que se paga al agendar se dice siempre, aunque el negocio no muestre
     * precios (0.79.0): nadie llega al pago sin saber cuánto es.
     *
     * @param  array<string, mixed>  $settings
     */
    public static function price(Workspace $workspace, BookingService $service, array $settings, ?BookingDecision $decision = null): ?string
    {
        return match (true) {
            // Con anticipo (0.82.0), las dos cifras: lo que vale y con cuánto se reserva.
            $decision?->payment === 'before' && $decision->amount !== null && (float) $decision->balance() > 0 => (string) __(':total · reservas con :deposit', [
                'total' => $service->withTax(self::money((string) $decision->total, (string) $decision->currency)), 'deposit' => self::money($decision->amount, (string) $decision->currency),
            ]),
            $decision?->payment === 'before' && $decision->amount !== null => $service->withTax(self::money($decision->amount, (string) $decision->currency)).' · '.__('se paga al agendar'),
            $decision?->payment === 'free' => (string) __('Sin costo para ti'),
            $decision?->payment === 'package' => (string) __('Con tu paquete'),
            default => $settings['show_price'] && $service->price !== null ? $service->withTax(self::money((string) $service->price, (string) $workspace->currency)) : null,
        };
    }

    /**
     * Lo que se dice junto a «Continuar al pago»: cuánto se guarda la hora, qué paga hoy y qué queda si es un anticipo (0.82.0)
     * y si se devuelve. Null si no se paga ahora.
     *
     * @return array{hold: string, split: string|null, refund: string}|null
     */
    public static function payment(BookingService $service, BookingDecision $decision): ?array
    {
        if ($decision->payment !== 'before') {
            return null;
        }
        $minutes = $decision->holdMinutes;
        $time = $minutes < 60 ? trans_choice('{1} :count minuto|[2,*] :count minutos', $minutes, ['count' => $minutes])
            : trans_choice('{1} :count hora|[2,*] :count horas', intdiv($minutes, 60), ['count' => intdiv($minutes, 60)]);

        $split = (float) $decision->balance() > 0 ? (string) __('Hoy pagas :amount. Quedan :left para el día de la cita.', [
            'amount' => self::money((string) $decision->amount, (string) $decision->currency), 'left' => self::money($decision->balance(), (string) $decision->currency),
        ]) : null;

        return ['hold' => __('Te apartamos la hora :time mientras pagas.', ['time' => $time]), 'split' => $split, 'refund' => self::refund($service)];
    }

    /** Si se devuelve el pago al cancelar, dicho antes de pagar. */
    public static function refund(BookingService $service): string
    {
        $hours = $service->refund_hours;

        return match (true) {
            $hours === null => __('Si cancelas, el pago no se devuelve.'),
            $hours === 0 => __('Si cancelas antes de la cita, te devolvemos el pago.'),
            default => trans_choice('{1} Si cancelas con :count hora o más de anticipación, te devolvemos el pago.|[2,*] Si cancelas con :count horas o más de anticipación, te devolvemos el pago.', $hours, ['count' => $hours]),
        };
    }

    /** @return array<string, mixed> el logo y la portada propios de la página (si no, el logo de Tu negocio) */
    public function brand(Workspace $workspace, string $key): array
    {
        $settings = BookingSettings::for($workspace);
        $url = fn (mixed $name) => is_string($name) && BookingImages::validName($name) ? self::base($key).'/reservar/i/'.$name : null;

        return array_filter(['logo' => $url($settings['logo']), 'cover' => $url($settings['cover'])]) + ['cover' => null];
    }

    /** @return array<string, string> personas que atienden el servicio (ID público ⇒ nombre), si hay más de una */
    public function staffOptions(?BookingService $service): array
    {
        if ($service === null) {
            return [];
        }
        $query = BookingStaff::query()->where('active', true)->orderBy('name');
        $ids = array_values((array) $service->staff_ids);
        if ($ids !== []) {
            $query->whereIn('id', $ids);
        }
        $staff = $query->get();

        return $staff->count() > 1 ? $staff->mapWithKeys(fn (BookingStaff $s) => [$s->publicId() => $s->name])->all() : [];
    }

    /**
     * Base de los enlaces de la página. Si la persona entró por un dominio propio verificado
     * de la agencia (M22), los enlaces y formularios se quedan en ese dominio.
     */
    public static function base(string $key): string
    {
        $host = request()->getHost();
        $origin = $host !== '' && CustomDomains::servable($host) ? 'https://'.$host : rtrim((string) config('app.url'), '/');

        return $origin.'/p/'.$key;
    }

    /** Mañana (antes de las 12), tarde (hasta las 6) o noche, para agrupar los horarios. */
    public static function period(int $hour): string
    {
        return $hour < 12 ? 'morning' : ($hour < 18 ? 'afternoon' : 'evening');
    }

    /** @throws InvalidArgumentException */
    public static function instant(mixed $value): CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?(Z|[+-]\d{2}:?\d{2})$/', $value)) {
            throw new InvalidArgumentException(__('Elige un horario.'));
        }

        return CarbonImmutable::parse($value);
    }

    private static function date(mixed $value, string $tz): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, $tz);

        return $date instanceof CarbonImmutable ? $date : null;
    }

    private static function month(mixed $value, string $tz): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value)) {
            return null;
        }

        return self::date($value.'-01', $tz);
    }

    /** «$80.000 COP», «$1,500.50 MXN»: siempre con la moneda (aquí se paga) y las cifras como en el país del negocio (0.84.0). */
    public static function money(string $amount, string $currency): string
    {
        return '$'.NumberStyle::format((float) $amount, OrderActions::decimals($currency)).' '.$currency;
    }

    /**
     * @param  list<array{0: string, 1: string}>  $carry
     * @param  array<string, string|null>  $extra
     */
    public static function query(array $carry, array $extra = []): string
    {
        $params = array_filter(array_merge(array_column($carry, 1, 0), $extra), fn ($v) => $v !== null && $v !== '');

        return $params === [] ? '' : '?'.http_build_query($params);
    }
}
