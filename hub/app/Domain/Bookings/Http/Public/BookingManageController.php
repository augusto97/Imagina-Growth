<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http\Public;

use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Holds\PlacePaidHold;
use App\Domain\Bookings\Holds\RefundPolicy;
use App\Domain\Bookings\Holds\ReleaseHold;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Bookings\Packages\PackageReturn;
use App\Domain\Bookings\Packages\PackageTexts;
use App\Domain\Bookings\Support\AppointmentNoticeLog;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Bookings\Support\ManageToken;
use App\Domain\Bookings\Support\SlotFinder;
use App\Domain\Bookings\Support\SlotTaken;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * La página de una cita (M18): `/p/{clave}/cita/{token}` para verla, confirmarla, reprogramarla o cancelarla sin iniciar
 * sesión, y su archivo de calendario. Sin sesión ni CSRF (routes/public): la protege su token de 40 caracteres
 * (`ManageToken`) y el límite por IP. Separada de la página de reservas en la 0.79.0. Mientras una hora apartada espera el
 * pago, en la misma dirección está su página (`BookingHoldPage`): pagarla, soltarla o elegir otra si el pago llegó tarde.
 */
final class BookingManageController
{
    public function __construct(
        private readonly PublicBooking $public,
        private readonly SlotFinder $finder,
        private readonly BookingPageParts $parts,
        private readonly BookingTicket $ticket,
        private readonly BookingHoldPage $holds,
        private readonly BookingBalancePage $balance,
    ) {}

    /** GET /p/{key}/cita/{token}?ok=…&reprogramar=1&mes=&dia=&hora= — la cita o, si todavía no existe, su hora apartada */
    public function manage(Request $request, string $key, string $token): Response
    {
        $ctx = $this->find($request, $key, $token, 60);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$workspace, $found] = $ctx;

        return PublicBooking::run($workspace, fn () => $found instanceof BookingHold ? $this->holds->show($request, $workspace, $key, $found)
            : $this->managePage($request, $workspace, $key, $found, []));
    }

    /**
     * GET /p/{key}/cita/{token}/estado — `{state, pay_until}`: la página de la hora apartada pregunta si ya llegó el pago (0.79.0).
     * Una cita con anticipo (0.82.0) trae también `balance`: `due`, `processing`, `closed`, `paid` o null.
     */
    public function status(Request $request, string $key, string $token): Response
    {
        $ctx = $this->find($request, $key, $token, 60, 'manage-state');
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$workspace, $found] = $ctx;
        $data = $found instanceof BookingHold ? PublicBooking::run($workspace, fn () => $this->holds->status($request, $workspace, $found))
            : ['state' => 'confirmed', 'pay_until' => null] + PublicBooking::run($workspace, fn () => $this->balance->status($request, $workspace, $found));

        return response()->json($data)->withHeaders(['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex', 'Referrer-Policy' => 'no-referrer']);
    }

    /** POST /p/{key}/cita/{token}/soltar — «Ya no la quiero» (0.79.0) */
    public function release(Request $request, string $key, string $token, ReleaseHold $release): Response
    {
        return $this->onHold($request, $key, $token, function (Workspace $workspace, BookingHold $hold) use ($release): void {
            $release->handle($hold, 'client');
        });
    }

    /** POST /p/{key}/cita/{token}/hora {start, persona?} — la hora de un pago que se quedó sin ella, sin volver a pagar (0.79.0) */
    public function place(Request $request, string $key, string $token, PlacePaidHold $place): Response
    {
        return $this->onHold($request, $key, $token, function (Workspace $workspace, BookingHold $hold) use ($request, $place): void {
            $place->handle($workspace, $hold, BookingPageParts::instant($request->input('start')), self::person($request));
        }, '?ok=pagada');
    }

    /** POST /p/{key}/cita/{token}/saldo — «Pagar lo que falta» (0.82.0): lleva a la pasarela; si no se puede, la página dice por qué */
    public function payBalance(Request $request, string $key, string $token): Response
    {
        $ctx = $this->appointment($request, $key, $token, 10, 'manage-balance');
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$workspace, $appointment] = $ctx;

        return PublicBooking::run($workspace, function () use ($request, $workspace, $key, $appointment): Response {
            $pay = $this->balance->pay($workspace, $appointment);

            return isset($pay['url']) ? self::to($pay['url']) : $this->managePage($request, $workspace, $key, $appointment->refresh(), ['form' => $pay['error']], $pay['status']);
        });
    }

    /** @param Closure(Workspace, BookingHold): void $do */
    private function onHold(Request $request, string $key, string $token, Closure $do, string $ok = ''): Response
    {
        $ctx = $this->find($request, $key, $token, 10);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$workspace, $hold] = $ctx;
        $url = BookingPageParts::base($key).'/cita/'.$token;
        if ($hold instanceof Appointment) {
            return self::to($url); // el pago llegó mientras tanto: ya es una cita
        }

        return PublicBooking::run($workspace, function () use ($request, $workspace, $key, $hold, $do, $url, $ok): Response {
            try {
                $do($workspace, $hold);
            } catch (SlotTaken|BookingBusy|InvalidArgumentException $e) {
                return $this->holds->show($request, $workspace, $key, $hold->refresh(), [$e instanceof SlotTaken ? 'start' : 'form' => $e->getMessage()], 409);
            }

            return self::to($url.$ok);
        });
    }

    /** POST /p/{key}/cita/{token}/{accion} — confirmar, reprogramar o cancelar */
    public function act(Request $request, string $key, string $token, string $action, ChangeAppointment $change): Response
    {
        $ctx = $this->appointment($request, $key, $token, 10);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$workspace, $appointment] = $ctx;

        return PublicBooking::run($workspace, function () use ($workspace, $appointment, $key, $token, $action, $request, $change): Response {
            if (! $appointment->isActive() || $appointment->starts_at->isPast()) {
                return $this->managePage($request, $workspace, $key, $appointment, ['form' => __('Esta cita ya no se puede cambiar. Escríbele al negocio.')], 409);
            }
            // La página le dijo que se le devolvía y el plazo se acabó mientras la miraba: se le vuelve a preguntar.
            if ($action === 'cancelar' && $request->input('devuelve') === '1' && ! RefundPolicy::onCancel($appointment, BookingService::query()->find($appointment->service_id))) {
                return $this->managePage($request, $workspace, $key, $appointment, ['form' => __('Ya pasó el plazo para la devolución: si la cancelas ahora, el pago no se devuelve.')], 409);
            }
            if ($action === 'cancelar' && $request->input('sesion') === '1' && ! PackageReturn::onCancel($appointment, PackageReturn::purchase($appointment))) {
                return $this->managePage($request, $workspace, $key, $appointment, ['form' => __('Ya pasó el plazo: si la cancelas ahora, no recuperas la sesión de tu paquete.')], 409);
            }
            try {
                $ok = match ($action) {
                    'confirmar' => $change->mark($workspace, $appointment, 'confirmed', 'contact')->status === 'confirmed' ? 'confirmada' : null,
                    'cancelar' => $change->cancel($workspace, $appointment, 'contact')->status === 'cancelled' ? 'cancelada' : null,
                    'reprogramar' => $change->reschedule($workspace, $appointment, BookingPageParts::instant($request->input('start')), 'contact', staffId: self::person($request))->isActive() ? 'reprogramada' : null,
                    default => null,
                };
            } catch (BookingBusy $e) {
                return $this->managePage($request, $workspace, $key, $appointment->refresh(), ['form' => $e->getMessage()], 409);
            } catch (SlotTaken|InvalidArgumentException $e) {
                $request->query->set('reprogramar', '1');
                $request->query->remove('hora');

                return $this->managePage($request, $workspace, $key, $appointment->refresh(), ['start' => $e->getMessage()], 409);
            }
            if ($ok === null) {
                return $this->public->missing($workspace);
            }

            return self::to(BookingPageParts::base($key).'/cita/'.$token.'?ok='.$ok);
        });
    }

    /** GET /p/{key}/cita/{token}/calendario.ics */
    public function ics(Request $request, string $key, string $token): Response
    {
        $ctx = $this->appointment($request, $key, $token, 60);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$workspace, $appointment] = $ctx;

        return PublicBooking::run($workspace, function () use ($workspace, $appointment, $key, $token): Response {
            $service = BookingService::query()->find($appointment->service_id);
            $business = (string) (BusinessProfile::for($workspace)['name'] ?: $workspace->name);
            $host = (string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'imagina.cloud');
            $esc = fn (string $v) => str_replace(['\\', ';', ',', "\r", "\n"], ['\\\\', '\;', '\,', '', '\n'], $v);
            $fmt = fn ($at) => CarbonImmutable::instance($at)->utc()->format('Ymd\THis\Z');
            $lines = [
                'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Imagina Growth//Agenda//ES', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
                'BEGIN:VEVENT',
                'UID:'.$appointment->publicId().'@'.$host,
                'DTSTAMP:'.$fmt($appointment->updated_at ?? now()),
                'DTSTART:'.$fmt($appointment->starts_at),
                'DTEND:'.$fmt($appointment->ends_at),
                'SUMMARY:'.$esc(($service->name ?? __('Cita')).' · '.$business),
                'LOCATION:'.$esc(BookingTicket::where($business, $service, $appointment)),
                'DESCRIPTION:'.$esc(__('Para reprogramar o cancelar: :url', ['url' => BookingPageParts::base($key).'/cita/'.$token])),
                'STATUS:'.($appointment->status === 'cancelled' ? 'CANCELLED' : 'CONFIRMED'),
                'SEQUENCE:'.max(0, (int) CarbonImmutable::instance($appointment->updated_at ?? now())->getTimestamp() % 100000),
                'END:VEVENT', 'END:VCALENDAR',
            ];

            return response(implode("\r\n", $lines)."\r\n", 200, [
                'Content-Type' => 'text/calendar; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="cita.ics"',
                'Cache-Control' => 'no-store, private',
                'X-Robots-Tag' => 'noindex',
            ]);
        });
    }

    /** @param array<string, string> $errors */
    private function managePage(Request $request, Workspace $workspace, string $key, Appointment $appointment, array $errors, int $status = 200): Response
    {
        $service = BookingService::query()->find($appointment->service_id);
        $tz = $workspace->timezone ?: 'America/Bogota';
        $start = CarbonImmutable::instance($appointment->starts_at);
        $end = CarbonImmutable::instance($appointment->ends_at);
        $changeable = $appointment->isActive() && $start->isFuture();
        $rescheduling = $changeable && $service !== null && ($request->query('reprogramar') === '1' || $request->input('reprogramar') === '1');
        $base = BookingPageParts::base($key).'/cita/'.$appointment->manage_token;
        $carry = [['reprogramar', '1']];
        $settings = BookingSettings::for($workspace);
        $back = $this->balance->back($request, $workspace, $appointment); // antes que nada: si el pago ya entró, deja la cita al día
        $ok = match (true) {
            is_array($back) => 'saldo',
            $back => null,
            default => self::ok($request, $appointment),
        };

        $picker = [];
        $newStart = null;
        if ($rescheduling) {
            $staffOptions = $this->parts->staffOptions($service);
            // Arranca con quien ya la atiende (0.84.0); si esa persona ya no está, los horarios son de quien pueda (0.78.0).
            $keeper = $this->finder->keeper($service, $appointment->staff_id);
            $staff = BookingPageParts::chosenPerson($request, $staffOptions, $keeper);
            $choice = BookingPageParts::choice($staffOptions, $staff, $keeper);
            $carry = [...$carry, ...$choice];
            try {
                $hora = $request->query('hora');
                $newStart = is_string($hora) && $hora !== '' && ! isset($errors['start']) ? BookingPageParts::instant($hora) : null;
            } catch (InvalidArgumentException) {
                $newStart = null;
            }
            // La cita de un paquete (0.83.0) no se puede mover más allá de lo que sirve; si el equipo la dejó después, hasta su hora de ahora.
            $purchase = $appointment->payment_status === 'package' ? PackageReturn::purchase($appointment) : null;
            $until = PackageReturn::movableUntil($appointment);
            if ($purchase !== null && $until !== null && $newStart !== null && $newStart->isAfter($until)) {
                $errors['start'] = PackageTexts::tooLate($workspace, $purchase);
                $newStart = null;
            }
            $who = $newStart !== null ? BookingPageParts::whoAt($this->finder->ignoring($appointment), $workspace, $service, $newStart, $staff, $keeper) : null;
            if ($newStart !== null && $who === false) {
                $request->query->set('dia', $newStart->setTimezone($tz)->format('Y-m-d'));
                $errors['start'] = __('Ese horario ya no está disponible. Elige otro.');
                $newStart = null;
            }
            $picker = $this->parts->picker($request, $workspace, $service, $staff, $staffOptions, $base, $carry, $appointment, until: $until, tooLate: $purchase !== null ? PackageTexts::noneBefore($workspace, $purchase) : null);
            $picker = ($newStart !== null ? BookingPageParts::attends(is_string($who) ? $who : null, $appointment->staff_id) : []) + $picker
                + ['pickUrl' => $base.BookingPageParts::query($carry), 'listChoice' => BookingPageParts::query($choice)];
        }

        return $this->public->view('bookings.manage', $workspace, $picker + $this->parts->brand($workspace, $key) + $this->ticket->data($workspace, $appointment, $service, $start, $end, $base) + [
            'ok' => $ok,
            // Por dónde salió de verdad la confirmación o el cambio (lote 0.4.0): sin canal, no se dice «te enviamos». Y solo
            // se nombra un canal si quien agendó escribió ese dato o sabemos quién es (0.79.0, `TypedContact`).
            'sentVia' => match ($ok) {
                'nueva', 'pagada' => AppointmentNoticeLog::deliveredVia($appointment, ['confirmation'], TypedContact::channels($workspace, $appointment)),
                'reprogramada' => AppointmentNoticeLog::deliveredVia($appointment, ['rescheduled'], TypedContact::channels($workspace, $appointment)),
                default => null,
            },
            'payment' => self::payment($appointment, $service),
            'package' => self::package($appointment),
            // Lo que falta si se reservó con un anticipo (0.82.0), y lo que acaba de pagar de eso.
            'balance' => BookingBalancePage::data($appointment),
            'balancePaid' => is_array($back) ? $back : null,
            'balanceBack' => $back === true,
            'upcoming' => $start->isFuture(),
            'settings' => $settings,
            'preview' => false,
            'status' => $appointment->status,
            'bookUrl' => $service !== null && $service->active ? BookingPageParts::base($key).'/reservar/'.$service->slug : null,
            'changeable' => $changeable,
            'rescheduling' => $rescheduling,
            'newStart' => $newStart?->toIso8601ZuluString(),
            'newLabel' => $newStart !== null ? Str::ucfirst(PublicBooking::day($newStart, $tz)).' · '.PublicBooking::time($newStart, $tz) : null,
            'base' => $base,
            'icsUrl' => $base.'/calendario.ics',
            'redirectUrl' => in_array($ok, ['nueva', 'pagada'], true) ? BookingTicket::redirect($settings['redirect_url']) : null,
            'errors' => $errors,
            'carry' => $carry,
        ], $status);
    }

    /**
     * Lo que la página dice del pago (0.79.0): cuánto pagó, si se le devuelve al cancelar (se advierte **antes**) y en qué va
     * la devolución. Null si no pagó por adelantado. Con un anticipo (0.82.0), `amount` es todo lo que ha pagado y `total`, lo que
     * vale, mientras falte algo por pagar. Si le devolvieron una parte y el negocio se quedó con lo demás (0.85.0), es una devolución:
     * `amount` es lo que se le devolvió y `total`, lo que había pagado. Mientras el negocio no la cierra, `returned` es lo que ya salió y
     * `amount`, lo que falta; si al cancelarla se acordó devolver solo una parte, `amount` es esa parte completa, `total`, lo que pagó y
     * `missing`, lo que falta de ella si ya salió algo.
     *
     * @return array{status: string, amount: string, refundable: bool, told: string|null, total: string|null, returned: string|null, missing: string|null}|null
     */
    private static function payment(Appointment $appointment, ?BookingService $service): ?array
    {
        if (! in_array($appointment->payment_status, ['paid', 'refund_due', 'refunded'], true)) {
            return null;
        }
        $money = fn (string $amount): string => BookingPageParts::money($amount, (string) $appointment->currency);
        [$back, $left, $due] = RefundPolicy::figures($appointment);
        $owes = $appointment->payment_status === 'refund_due' && (float) $due > 0;
        $part = $owes && (float) $due < (float) $left;
        $returned = ! $owes && ($appointment->payment_status !== 'paid' || (! $appointment->isActive() && (float) $back > 0));

        return [
            'status' => $returned ? 'refunded' : $appointment->payment_status,
            'amount' => $money(match (true) {
                $returned => $back, $part => Decimal::add($back, $due), $owes => $due, default => $left,
            }),
            'refundable' => RefundPolicy::onCancel($appointment, $service),
            'told' => RefundPolicy::told($appointment, $service),
            'total' => match (true) {
                $returned, $part => (float) $left > 0 ? $money(Decimal::add($back, $left)) : null,
                default => (float) $appointment->balance_due > 0 ? $money((string) $appointment->total) : null,
            },
            'returned' => $owes && (float) $back > 0 ? $money($back) : null,
            'missing' => $part && (float) $back > 0 ? $money($due) : null,
        ];
    }

    /**
     * Lo que la página dice de una cita de un paquete (0.83.0): qué número es, si recupera la sesión al cancelar (se advierte **antes**)
     * y si la recuperó. Null si no es de un paquete.
     *
     * @return array{position: string|null, returns: bool, before: string|null, after: string|null}|null
     */
    private static function package(Appointment $appointment): ?array
    {
        return $appointment->payment_status !== 'package' ? null : [
            'position' => PackageTexts::position($appointment), 'returns' => PackageReturn::onCancel($appointment, PackageReturn::purchase($appointment)),
            'before' => $appointment->isActive() ? PackageReturn::before($appointment) : null,
            'after' => $appointment->status === 'cancelled' ? PackageReturn::after($appointment) : null,
        ];
    }

    /** Con quién la quiere al cambiarla de hora: la persona que vio al confirmar o, si no llega, quien pueda (0.78.0). */
    private static function person(Request $request): ?string
    {
        $id = $request->input('persona');

        return is_string($id) && $id !== '' ? BookingStaff::findByPublicId($id)?->id : null;
    }

    /** @return array{0: Workspace, 1: Appointment}|Response */
    private function appointment(Request $request, string $key, string $token, int $perMinute, string $bucket = 'manage'): array|Response
    {
        $ctx = $this->find($request, $key, $token, $perMinute, $bucket);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$workspace, $found] = $ctx;

        return $found instanceof Appointment ? [$workspace, $found] : $this->public->missing($workspace);
    }

    /**
     * La cita de ese token o, si todavía no existe, su hora apartada (0.79.0).
     *
     * @return array{0: Workspace, 1: Appointment|BookingHold}|Response
     */
    private function find(Request $request, string $key, string $token, int $perMinute, string $bucket = 'manage'): array|Response
    {
        $ctx = $this->public->resolve($key);
        if ($ctx === null || ! preg_match(ManageToken::PATTERN, $token)) {
            return $this->public->missing(null);
        }
        if ($this->public->limited($request, $bucket, $perMinute)) {
            return $this->public->missing($ctx[0], 429);
        }
        $found = ManageToken::find($ctx[0]->id, $token) ?? ManageToken::findHold($ctx[0]->id, $token);

        return $found === null ? $this->public->missing($ctx[0]) : [$ctx[0], $found];
    }

    private static function to(string $url): Response
    {
        return redirect()->to($url, 303)->withHeaders(['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer']);
    }

    /** Lo que acaba de pasar. Vuelve de la pasarela y su cita ya nació: es la que acaba de pagar. */
    private static function ok(Request $request, Appointment $appointment): ?string
    {
        $ok = $request->query('ok');
        $paid = RefundPolicy::paid($appointment);

        return match (true) {
            $ok === 'pagada' || BookingHoldPage::isBack($request) => $paid && $appointment->isActive() ? 'pagada' : null,
            in_array($ok, ['nueva', 'confirmada', 'cancelada', 'reprogramada'], true) => $ok,
            default => null,
        };
    }
}
