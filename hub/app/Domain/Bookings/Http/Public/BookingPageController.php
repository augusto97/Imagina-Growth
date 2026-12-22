<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http\Public;

use App\Domain\Agency\Domains\CustomDomains;
use App\Domain\Bookings\Actions\BookAppointment;
use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Bookings\Calendars\MeetingLinks;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Bookings\Support\AppointmentNoticeLog;
use App\Domain\Bookings\Support\BookingImages;
use App\Domain\Bookings\Support\BookingPagePreview;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Bookings\Support\ManageToken;
use App\Domain\Bookings\Support\SlotFinder;
use App\Domain\Bookings\Support\SlotTaken;
use App\Domain\Capture\Support\WhatsAppNumber;
use App\Domain\Contacts\Actions\CaptureContact;
use App\Domain\Contacts\Data\CaptureInput;
use App\Domain\Onsite\Support\PublicWidgetConfig;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Net\BotSignals;
use App\Support\Net\ClientIp;
use App\Support\Net\FormStamp;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Página pública de reservas (M18): `/p/{clave}/reservar[/{servicio}]`, al estilo de Calendly (0.59.0): el servicio,
 * un calendario del mes con los días libres y las horas del día, tus datos (con las preguntas del servicio) y la
 * confirmación con «Agregar a Google, Outlook o .ics». Se ve igual sin JavaScript (enlaces y un formulario normal),
 * en el celular primero, con la marca y los textos del negocio. Sin sesión ni CSRF (routes/public): la protege el
 * límite por IP. Los horarios salen de `SlotFinder` en la zona horaria del negocio y `BookAppointment` vuelve a
 * revisar el horario dentro de la transacción. Con `?vista={token}` pinta los ajustes sin guardar del panel
 * (`BookingPagePreview`) y no agenda.
 */
final class BookingPageController
{
    private const CARRY = ['aid', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'gclid', 'fbclid', 'ttclid'];

    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly PublicBooking $public,
        private readonly SlotFinder $finder,
    ) {}

    /** GET /p/{key}/reservar — los servicios del negocio (con uno solo, ese) */
    public function index(Request $request, string $key): Response
    {
        $ctx = $this->public->resolve($key);
        if ($ctx === null || $this->public->limited($request, 'page', 60)) {
            return $this->public->missing(null, $ctx === null ? 404 : 429);
        }
        [$workspace] = $ctx;
        if (! $this->public->bookable($workspace)) {
            return $this->public->missing($workspace);
        }

        return $this->current->run($workspace, function () use ($workspace, $key, $request): Response {
            $preview = BookingPagePreview::apply($workspace, $request->query('vista'));
            $settings = BookingSettings::for($workspace);
            $services = BookingService::query()->where('active', true)->orderBy('name')->get();
            if ((! $settings['enabled'] && ! $preview) || $services->isEmpty()) {
                return $this->public->missing($workspace);
            }
            if ($preview && $request->query('paso') === 'confirmacion') {
                return $this->sample($request, $workspace, $key, $services->first());
            }
            if ($services->count() === 1) {
                return $this->page($request, $workspace, $key, $services->first(), [], [], 200, $preview);
            }
            $carry = self::carryFields($request, $preview);

            return $this->public->view('bookings.services', $workspace, $this->brand($workspace, $key) + [
                'settings' => $settings,
                'preview' => $preview,
                'services' => $services->map(fn (BookingService $s) => [
                    'name' => $s->name, 'description' => $s->description, 'duration' => $s->duration_min,
                    'price' => $s->price !== null ? self::money((string) $s->price, (string) $workspace->currency) : null,
                    'location' => Str::ucfirst((string) __('booking.location.'.$s->location)), 'location_kind' => $s->location,
                    'color' => $s->color,
                    'url' => self::base($key).'/reservar/'.$s->slug.self::query($carry),
                ])->all(),
            ]);
        });
    }

    /** GET /p/{key}/reservar/{slug}?mes=Y-m&dia=Y-m-d&hora=ISO&persona=sf_… */
    public function show(Request $request, string $key, string $slug): Response
    {
        $ctx = $this->public->resolve($key);
        if ($ctx === null || $this->public->limited($request, 'page', 60)) {
            return $this->public->missing(null, $ctx === null ? 404 : 429);
        }
        [$workspace] = $ctx;
        if (! $this->public->bookable($workspace)) {
            return $this->public->missing($workspace);
        }

        return $this->current->run($workspace, function () use ($workspace, $key, $slug, $request): Response {
            $preview = BookingPagePreview::apply($workspace, $request->query('vista'));
            $service = BookingService::query()->where('slug', $slug)->where('active', true)->first();
            if ($service === null || (! BookingSettings::for($workspace)['enabled'] && ! $preview)) {
                return $this->public->missing($workspace);
            }
            if ($preview && $request->query('paso') === 'confirmacion') {
                return $this->sample($request, $workspace, $key, $service);
            }

            return $this->page($request, $workspace, $key, $service, [], [], 200, $preview);
        });
    }

    /** POST /p/{key}/reservar/{slug} (formulario) */
    public function store(Request $request, string $key, string $slug, CaptureContact $capture, BookAppointment $book, PublicWidgetConfig $widgets): Response
    {
        $ctx = $this->public->resolve($key);
        if ($ctx === null || $this->public->limited($request, 'book', 10)) {
            return $this->public->missing(null, $ctx === null ? 404 : 429);
        }
        [$workspace, $site] = $ctx;
        if (! $this->public->bookable($workspace)) {
            return $this->public->missing($workspace);
        }

        return $this->current->run($workspace, function () use ($workspace, $site, $key, $slug, $request, $capture, $book, $widgets): Response {
            $settings = BookingSettings::for($workspace);
            $service = BookingService::query()->where('slug', $slug)->where('active', true)->first();
            if ($service === null || ! $settings['enabled']) {
                return $this->public->missing($workspace);
            }
            // Señales de persona (0.67.0, B7): el campo trampa lleno o un envío más rápido que una persona vuelve al
            // calendario sin reservar ni avisar a nadie; sin sello (una página vieja o un robot que publica directo), se
            // vuelven a pedir los datos.
            $age = FormStamp::age(self::stampScope($workspace), $request->input('t'));
            $now = now()->getTimestamp();
            if (BotSignals::trapped($request->all()) || ($age !== null && BotSignals::tooFast($now - $age, $now))) {
                return redirect()->to(self::base($key).'/reservar/'.$service->slug, 303)->withHeaders(['Cache-Control' => 'no-store, private']);
            }
            if ($age === null) {
                return $this->page($request, $workspace, $key, $service, ['form' => __('La página estuvo abierta mucho tiempo. Revisa tus datos y vuelve a enviarlos.')], $request->except('t'), 422);
            }
            $phoneRule = $settings['require_phone'] ? 'required' : ($settings['require_email'] ? 'nullable' : 'required_without:email');
            $validator = Validator::make($request->all(), [
                'start' => ['required', 'date'],
                'persona' => ['nullable', 'string', 'max:40'],
                'name' => ['required', 'string', 'min:2', 'max:80'],
                'phone' => [$phoneRule, 'nullable', 'string', 'max:30'],
                'email' => [$settings['require_email'] ? 'required' : 'nullable', 'email', 'max:255'],
                'notes' => ['nullable', 'string', 'max:500'],
                'consent' => ['nullable', 'array'],
                'answers' => ['nullable', 'array'],
            ], [], ['start' => __('horario'), 'name' => __('nombre'), 'phone' => __('WhatsApp'), 'email' => __('correo'), 'notes' => __('nota')]);
            $errors = $validator->fails() ? self::flat($validator->errors()->toArray()) : [];
            [$answers, $answerErrors] = self::answers($service, $request->input('answers'));
            $errors += $answerErrors;
            if ($errors !== []) {
                return $this->page($request, $workspace, $key, $service, $errors, $request->all(), 422);
            }
            $staff = is_string($request->input('persona')) && $request->input('persona') !== '' ? BookingStaff::findByPublicId((string) $request->input('persona')) : null;
            $offered = array_column($widgets->legalConsents($workspace), 'channel');
            $consents = [];
            foreach ((array) $settings['consent_channels'] as $channel) {
                if (in_array($channel, $offered, true)) {
                    $consents[(string) $channel] = (bool) ($request->input('consent.'.$channel) ?? false);
                }
            }
            [$first, $last] = self::splitName((string) $request->input('name'));
            try {
                $start = self::instant($request->input('start'));
            } catch (InvalidArgumentException $e) {
                return $this->page($request, $workspace, $key, $service, ['start' => $e->getMessage()], $request->except('start'), 422);
            }
            // Citas nuevas de una misma red al día en este negocio (0.67.0, B7): un robot ya no llena la agenda.
            $daily = 'igr-booking-day:'.$workspace->id.':'.ClientIp::key($request);
            if (RateLimiter::tooManyAttempts($daily, max(1, (int) config('igr-public.forms.bookings_per_network_per_day', 10)))) {
                $response = $this->page($request, $workspace, $key, $service, ['form' => __('Recibimos muchas reservas seguidas desde tu conexión. Escríbenos directamente para agendar.')], $request->all(), 429);
                $response->headers->set('Retry-After', (string) RateLimiter::availableIn($daily));

                return $response;
            }
            try {
                $result = $capture->handle($workspace, $site, new CaptureInput(
                    source: 'booking', email: self::clean($request->input('email')), phone: self::clean($request->input('phone')),
                    firstName: $first, lastName: $last, anonymousId: self::aid($request->input('aid')), consents: $consents,
                    pageUrl: $request->fullUrl(), ip: $request->ip(), userAgent: (string) $request->userAgent(),
                ));
                // Citas por venir de la misma persona (su WhatsApp o su correo): más que esto es alguien usando el dato
                // de otro o llenando la agenda (0.67.0, B7).
                $max = max(1, (int) config('igr-public.forms.bookings_per_destination', 3));
                if (Appointment::query()->where('contact_id', $result->contact->id)->whereIn('status', Appointment::ACTIVE)->where('starts_at', '>', now())->count() >= $max) {
                    return $this->page($request, $workspace, $key, $service, ['form' => trans_choice('{1} Ya tienes una cita por venir con nosotros. Para otra, cambia esa cita o escríbenos.|[2,*] Ya tienes :count citas por venir con nosotros. Para otra, cambia una de ellas o escríbenos.', $max, ['count' => $max])], $request->all(), 422);
                }
                $appointment = $book->handle(
                    $workspace, $service, $start, $staff?->id, $result->contact->id, 'page',
                    $settings['ask_notes'] ? self::clean($request->input('notes')) : null, self::source($request), $site?->id, answers: $answers,
                );
            } catch (InvalidArgumentException $e) {
                return $this->page($request, $workspace, $key, $service, ['phone' => $e->getMessage()], $request->all(), 422);
            } catch (SlotTaken $e) {
                // Vuelve al calendario de ese día con el aviso: el horario se lo llevó alguien más.
                $request->query->set('dia', $start->setTimezone($workspace->timezone ?: 'America/Bogota')->format('Y-m-d'));

                return $this->page($request, $workspace, $key, $service, ['start' => $e->getMessage()], $request->except('start'), 409);
            }

            RateLimiter::hit($daily, 86400);

            return redirect()->to(self::base($key).'/cita/'.$appointment->manage_token.'?ok=nueva', 303)->withHeaders(['Cache-Control' => 'no-store, private']);
        });
    }

    /** El alcance del sello de tiempo del formulario de reserva: el negocio. */
    private static function stampScope(Workspace $workspace): string
    {
        return 'booking|'.$workspace->id;
    }

    /** GET /p/{key}/cita/{token}?ok=…&reprogramar=1&mes=&dia=&hora= */
    public function manage(Request $request, string $key, string $token): Response
    {
        $ctx = $this->appointment($request, $key, $token, 60);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$workspace, $appointment] = $ctx;

        return $this->current->run($workspace, fn () => $this->managePage($request, $workspace, $key, $appointment, []));
    }

    /** POST /p/{key}/cita/{token}/{accion} — confirmar, reprogramar o cancelar */
    public function act(Request $request, string $key, string $token, string $action, ChangeAppointment $change): Response
    {
        $ctx = $this->appointment($request, $key, $token, 10);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$workspace, $appointment] = $ctx;

        return $this->current->run($workspace, function () use ($workspace, $appointment, $key, $token, $action, $request, $change): Response {
            if (! $appointment->isActive() || $appointment->starts_at->isPast()) {
                return $this->managePage($request, $workspace, $key, $appointment, ['form' => __('Esta cita ya no se puede cambiar. Escríbele al negocio.')], 409);
            }
            try {
                $ok = match ($action) {
                    'confirmar' => $change->mark($workspace, $appointment, 'confirmed', 'contact')->status === 'confirmed' ? 'confirmada' : null,
                    'cancelar' => $change->cancel($workspace, $appointment, 'contact')->status === 'cancelled' ? 'cancelada' : null,
                    'reprogramar' => $change->reschedule($workspace, $appointment, self::instant($request->input('start')), 'contact', staffId: self::person($request))->status === 'rescheduled' ? 'reprogramada' : null,
                    default => null,
                };
            } catch (SlotTaken|InvalidArgumentException $e) {
                $request->query->set('reprogramar', '1');
                $request->query->remove('hora');

                return $this->managePage($request, $workspace, $key, $appointment->refresh(), ['start' => $e->getMessage()], 409);
            }
            if ($ok === null) {
                return $this->public->missing($workspace);
            }

            return redirect()->to(self::base($key).'/cita/'.$token.'?ok='.$ok, 303)->withHeaders(['Cache-Control' => 'no-store, private']);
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

        return $this->current->run($workspace, function () use ($workspace, $appointment, $key, $token): Response {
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
                'LOCATION:'.$esc(self::where($business, $service, $appointment)),
                'DESCRIPTION:'.$esc(__('Para reprogramar o cancelar: :url', ['url' => self::base($key).'/cita/'.$token])),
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

    /** GET /p/{key}/reservar/i/{nombre} — el logo o la portada de la página, solo si siguen en los ajustes. */
    public function image(BookingImages $images, string $key, string $name): Response
    {
        $ctx = $this->public->resolve($key);
        if ($ctx === null || ! BookingImages::validName($name)) {
            return response('', 404);
        }
        $settings = BookingSettings::for($ctx[0]);
        $path = BookingImages::dir($ctx[0]).'/'.$name;
        if (! in_array($name, [$settings['logo'], $settings['cover']], true) || ! $images->disk()->exists($path)) {
            return response('', 404);
        }

        return response((string) $images->disk()->get($path), 200, [
            'Content-Type' => str_ends_with($name, '.png') ? 'image/png' : 'image/jpeg',
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * La página de un servicio: el calendario (paso «día y hora») o, con un horario libre elegido, tus datos.
     *
     * @param  array<string, string>  $errors
     * @param  array<string, mixed>  $old
     */
    private function page(Request $request, Workspace $workspace, string $key, BookingService $service, array $errors, array $old, int $status = 200, bool $preview = false): Response
    {
        $settings = BookingSettings::for($workspace);
        $tz = $workspace->timezone ?: 'America/Bogota';
        $carry = self::carryFields($request, $preview);
        $selfUrl = self::base($key).'/reservar/'.$service->slug;
        $staffOptions = $this->staffOptions($service);
        $persona = $request->query('persona', $old['persona'] ?? null);
        $staff = is_string($persona) && $persona !== '' ? BookingStaff::findByPublicId($persona) : null;
        if ($staff !== null && ! array_key_exists($staff->publicId(), $staffOptions)) {
            $staff = null;
        }

        // ¿Ya eligió el horario? Del formulario que volvió con errores, o de `?hora=` si sigue libre.
        $chosen = null;
        $posted = array_key_exists('start', $old);
        try {
            $wanted = $posted ? $old['start'] : $request->query('hora');
            $chosen = is_string($wanted) && $wanted !== '' && ! isset($errors['start']) ? self::instant($wanted) : null;
        } catch (InvalidArgumentException $e) {
            $errors['start'] ??= $e->getMessage();
        }
        if ($chosen !== null && ! $posted && $this->finder->freeAt($workspace, $service, $chosen, $staff?->id) === false) {
            $request->query->set('dia', $chosen->setTimezone($tz)->format('Y-m-d'));
            $errors['start'] = __('Ese horario ya no está disponible. Elige otro.');
            $chosen = null;
        }

        $data = $this->brand($workspace, $key) + [
            'settings' => $settings,
            'preview' => $preview,
            'service' => $this->serviceCard($workspace, $service, $settings),
            'servicesUrl' => BookingService::query()->where('active', true)->count() > 1 ? self::base($key).'/reservar'.self::query($carry) : null,
            'errors' => $errors,
            'old' => $old,
            'carry' => $carry,
            'persona' => $staff?->publicId(),
            'staffName' => $staff?->name,
        ];
        if ($chosen === null) {
            return $this->public->view('bookings.page', $workspace, $data + ['step' => 'pick']
                + $this->picker($request, $workspace, $service, $staff, $staffOptions, $selfUrl, $carry), $status);
        }

        $consents = [];
        $wantedChannels = (array) $settings['consent_channels'];
        foreach (app(PublicWidgetConfig::class)->legalConsents($workspace) as $text) {
            if (in_array($text['channel'], $wantedChannels, true)) {
                $consents[] = $text;
            }
        }
        $end = $chosen->addMinutes($service->duration_min);
        $localDay = $chosen->setTimezone($tz)->format('Y-m-d');

        return $this->public->view('bookings.page', $workspace, $data + [
            'step' => 'details',
            'action' => $selfUrl,
            'start' => $chosen->toIso8601ZuluString(),
            'chosenDay' => Str::ucfirst(PublicBooking::day($chosen, $tz)),
            'chosenTime' => PublicBooking::time($chosen, $tz).' – '.PublicBooking::time($end, $tz),
            'changeUrl' => $selfUrl.self::query($carry, ['mes' => substr($localDay, 0, 7), 'dia' => $localDay, 'persona' => $staff?->publicId()]),
            'questions' => $service->questionList(),
            'consents' => $consents,
            'stamp' => FormStamp::issue(self::stampScope($workspace)),
        ], $status);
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
        $base = self::base($key).'/cita/'.$appointment->manage_token;
        $carry = [['reprogramar', '1']];
        $settings = BookingSettings::for($workspace);

        $picker = [];
        $newStart = null;
        if ($rescheduling) {
            $staffOptions = $this->staffOptions($service);
            // Si quien la atendía ya no está, los horarios son de quien pueda (0.78.0).
            $same = $this->finder->keeper($service, $appointment->staff_id);
            $staff = count($staffOptions) <= 1 && $same !== null ? BookingStaff::query()->find($same) : null;
            $persona = $request->query('persona');
            if (is_string($persona) && $persona !== '' && ($picked = BookingStaff::findByPublicId($persona)) !== null && array_key_exists($picked->publicId(), $staffOptions)) {
                $staff = $picked;
            }
            try {
                $hora = $request->query('hora');
                $newStart = is_string($hora) && $hora !== '' && ! isset($errors['start']) ? self::instant($hora) : null;
            } catch (InvalidArgumentException) {
                $newStart = null;
            }
            if ($newStart !== null && $this->finder->ignoring($appointment)->freeAt($workspace, $service, $newStart, $staff?->id) === false) {
                $request->query->set('dia', $newStart->setTimezone($tz)->format('Y-m-d'));
                $errors['start'] = __('Ese horario ya no está disponible. Elige otro.');
                $newStart = null;
            }
            $picker = $this->picker($request, $workspace, $service, $staff, $staffOptions, $base, $carry, $appointment)
                + ['persona' => $staff !== null && count($staffOptions) > 1 ? $staff->publicId() : null];
        }

        return $this->public->view('bookings.manage', $workspace, $picker + $this->brand($workspace, $key) + $this->ticket($workspace, $appointment, $service, $start, $end, $base) + [
            'ok' => self::ok($request),
            // Por dónde salió de verdad la confirmación o el cambio (lote 0.4.0): sin canal, no se dice «te enviamos».
            'sentVia' => match (self::ok($request)) {
                'nueva' => AppointmentNoticeLog::deliveredVia($appointment, ['confirmation']),
                'reprogramada' => AppointmentNoticeLog::deliveredVia($appointment, ['rescheduled']),
                default => null,
            },
            'settings' => $settings,
            'preview' => false,
            'status' => $appointment->status,
            'bookUrl' => $service !== null && $service->active ? self::base($key).'/reservar/'.$service->slug : null,
            'changeable' => $changeable,
            'rescheduling' => $rescheduling,
            'newStart' => $newStart?->toIso8601ZuluString(),
            'newLabel' => $newStart !== null ? Str::ucfirst(PublicBooking::day($newStart, $tz)).' · '.PublicBooking::time($newStart, $tz) : null,
            'pickUrl' => $base.'?reprogramar=1',
            'base' => $base,
            'icsUrl' => $base.'/calendario.ics',
            'redirectUrl' => self::ok($request) === 'nueva' ? self::redirect($settings['redirect_url']) : null,
            'errors' => $errors,
            'carry' => $carry,
        ], $status);
    }

    /** Con quién la quiere al cambiarla de hora: la persona que eligió o, si no eligió, quien pueda (0.78.0). */
    private static function person(Request $request): ?string
    {
        $id = $request->input('persona');

        return is_string($id) && $id !== '' ? BookingStaff::findByPublicId($id)?->id : null;
    }

    /**
     * La confirmación de muestra para la vista previa del panel (`?vista=…&paso=confirmacion`): una cita de ejemplo
     * en el próximo horario libre, sin guardar nada y con los botones apagados.
     */
    private function sample(Request $request, Workspace $workspace, string $key, BookingService $service): Response
    {
        $tz = $workspace->timezone ?: 'America/Bogota';
        $settings = BookingSettings::for($workspace);
        $next = $this->finder->slots($workspace, $service, CarbonImmutable::now($tz)->startOfDay(), 14)[0]['start'] ?? null;
        $start = $next ?? CarbonImmutable::now($tz)->addDay()->setTime(10, 0)->utc();
        $end = $start->addMinutes($service->duration_min);
        $appointment = new Appointment(['status' => 'booked']);

        return $this->public->view('bookings.manage', $workspace, $this->brand($workspace, $key) + $this->ticket($workspace, $appointment, $service, $start, $end, '#') + [
            'ok' => 'nueva', 'sentVia' => 'whatsapp', 'settings' => $settings, 'preview' => true, 'status' => 'booked',
            'bookUrl' => null, 'changeable' => true, 'rescheduling' => false, 'newStart' => null, 'newLabel' => null, 'pickUrl' => '#',
            'base' => '#', 'icsUrl' => '#', 'redirectUrl' => self::redirect($settings['redirect_url']), 'errors' => [], 'carry' => [],
        ]);
    }

    /** @return array<string, mixed> lo que la confirmación y la página de la cita dicen de ella */
    private function ticket(Workspace $workspace, Appointment $appointment, ?BookingService $service, CarbonImmutable $start, CarbonImmutable $end, string $base): array
    {
        $tz = $workspace->timezone ?: 'America/Bogota';
        $settings = BookingSettings::for($workspace);
        $business = (string) (BusinessProfile::for($workspace)['name'] ?: $workspace->name);
        $serviceName = $service->name ?? __('Cita');
        $title = $serviceName.' · '.$business;
        $details = __('Para reprogramar o cancelar: :url', ['url' => $base]);
        $where = self::where($business, $service, $appointment);
        // El enlace de la reunión de Meet o Teams de esta cita (0.60.0) o el enlace fijo del servicio.
        $detail = MeetingLinks::detail($appointment, $service);
        $kind = $service->location ?? 'onsite';
        $meeting = $appointment->meeting_url !== null ? MeetingLinks::label($appointment->meeting_provider) : null;

        return [
            'service' => $service !== null ? $this->serviceCard($workspace, $service, $settings) : [
                'name' => $serviceName, 'description' => null, 'duration' => null, 'price' => null,
                'location' => Str::ucfirst((string) __('booking.location.onsite')), 'location_kind' => 'onsite', 'location_detail' => null, 'color' => null,
            ],
            'day' => Str::ucfirst(PublicBooking::day($start, $tz)),
            'time' => PublicBooking::time($start, $tz),
            'endTime' => PublicBooking::time($end, $tz),
            'staffName' => $appointment->staff_id !== null ? BookingStaff::query()->find($appointment->staff_id)?->name : null,
            // Quien tiene el enlace de la cita ve el detalle completo: la dirección con mapa o el enlace de la videollamada.
            'place' => match (true) {
                $detail === null => null,
                $kind === 'online' && str_starts_with($detail, 'https://') => ['kind' => 'online', 'text' => $detail, 'url' => $detail, 'app' => $meeting],
                $kind === 'onsite' => ['kind' => 'onsite', 'text' => $detail, 'url' => 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($detail)],
                default => ['kind' => $kind, 'text' => $detail, 'url' => null],
            },
            'googleUrl' => self::googleCalendarUrl($title, $start, $end, $details, $where),
            'outlookUrl' => self::outlookCalendarUrl($title, $start, $end, $details, $where),
            'whatsappUrl' => self::whatsappUrl($workspace, __('Hola, tengo una cita de :service el :day a las :time.', [
                'service' => $serviceName, 'day' => PublicBooking::day($start, $tz), 'time' => PublicBooking::time($start, $tz),
            ])),
        ];
    }

    /**
     * El calendario del mes (`mes`, o el del día `dia`; sin ninguno, el primero con horarios libres) y las horas
     * del día elegido. Cada día y cada hora son enlaces: funciona sin JavaScript.
     *
     * @param  array<string, string>  $staffOptions
     * @param  list<array{0: string, 1: string}>  $carry
     * @return array<string, mixed>
     */
    private function picker(Request $request, Workspace $workspace, BookingService $service, ?BookingStaff $staff, array $staffOptions, string $selfUrl, array $carry, ?Appointment $moving = null): array
    {
        $tz = $workspace->timezone ?: 'America/Bogota';
        $today = CarbonImmutable::now($tz)->startOfDay();
        $latest = CarbonImmutable::now($tz)->addDays($service->max_days_ahead)->startOfDay();
        $wantedDay = self::date($request->query('dia'), $tz);
        $month = self::month($request->query('mes'), $tz) ?? $wantedDay?->startOfMonth() ?? self::date($request->query('desde'), $tz)?->startOfMonth();
        $auto = $month === null;
        $month = ($month ?? $today->startOfMonth())->max($today->startOfMonth())->min($latest->startOfMonth());
        $persona = $staff !== null && count($staffOptions) > 1 ? $staff->publicId() : null;

        $finder = $moving !== null ? $this->finder->ignoring($moving) : $this->finder;
        $slots = $this->monthSlots($finder, $workspace, $service, $month, $today, $latest, $staff?->id);
        if ($auto && $slots === [] && $month->addMonth()->lessThanOrEqualTo($latest)) {
            // Sin mes pedido y sin horarios en lo que queda de este: abre el siguiente.
            $month = $month->addMonth();
            $slots = $this->monthSlots($finder, $workspace, $service, $month, $today, $latest, $staff?->id);
        }

        $days = [];
        foreach ($slots as $slot) {
            $local = $slot['start']->setTimezone($tz);
            $date = $local->format('Y-m-d');
            $value = $slot['start']->toIso8601ZuluString();
            $days[$date][$value] ??= ['value' => $value, 'label' => $local->format('g:i a'), 'period' => self::period((int) $local->format('G')),
                'full' => Str::ucfirst(PublicBooking::day($slot['start'], $tz)).' · '.$local->format('g:i a')];
        }
        $selected = $wantedDay !== null && isset($days[$wantedDay->format('Y-m-d')]) ? $wantedDay->format('Y-m-d') : (array_key_first($days) ?? null);
        $link = fn (array $params) => $selfUrl.self::query($carry, $params + ['persona' => $persona]);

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
        $times = [];
        foreach ($selected !== null ? $days[$selected] : [] as $slot) {
            $times[$slot['period']][] = $slot + ['url' => $link(['mes' => $month->format('Y-m'), 'dia' => $selected, 'hora' => $slot['value']])];
        }

        return [
            'monthLabel' => Str::ucfirst(PublicBooking::es($month)->isoFormat('MMMM [de] YYYY')),
            'weekdays' => array_map(fn (int $d) => Str::ucfirst(rtrim(PublicBooking::es($month->startOfWeek(CarbonImmutable::MONDAY)->addDays($d))->isoFormat('ddd'), '.')), range(0, 6)),
            'weeks' => $weeks,
            'prevUrl' => $prev->greaterThanOrEqualTo($today->startOfMonth()) ? $link(['mes' => $prev->format('Y-m')]) : null,
            'nextUrl' => $next->lessThanOrEqualTo($latest) ? $link(['mes' => $next->format('Y-m')]) : null,
            'selectedDay' => $selected,
            'selectedDayLabel' => $selected !== null ? Str::ucfirst(PublicBooking::day(CarbonImmutable::parse($selected, $tz), $tz)) : null,
            'times' => $times,
            'monthEmpty' => $days === [],
            'staffOptions' => $staffOptions,
            'persona' => $persona,
            'selfUrl' => $selfUrl,
            'monthValue' => $month->format('Y-m'),
        ];
    }

    /** @return list<array{start: CarbonImmutable, end: CarbonImmutable, staff_id: string|null}> */
    private function monthSlots(SlotFinder $finder, Workspace $workspace, BookingService $service, CarbonImmutable $month, CarbonImmutable $today, CarbonImmutable $latest, ?string $staffId): array
    {
        $from = $month->max($today);
        $to = $month->endOfMonth()->startOfDay()->min($latest);
        if ($to->lessThan($from)) {
            return [];
        }

        return $finder->slots($workspace, $service, $from, (int) $from->diffInDays($to) + 1, $staffId);
    }

    /**
     * Lo que la página dice del servicio, según lo que el negocio quiere mostrar.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function serviceCard(Workspace $workspace, BookingService $service, array $settings): array
    {
        return [
            'name' => $service->name, 'description' => $service->description,
            'duration' => $settings['show_duration'] ? $service->duration_min : null,
            'price' => $settings['show_price'] && $service->price !== null ? self::money((string) $service->price, (string) $workspace->currency) : null,
            'location' => Str::ucfirst((string) __('booking.location.'.$service->location)), 'location_kind' => $service->location,
            'location_detail' => $service->publicLocationDetail(),
            'color' => $service->color,
        ];
    }

    /** @return array<string, mixed> el logo y la portada propios de la página (si no, el logo de Tu negocio) */
    private function brand(Workspace $workspace, string $key): array
    {
        $settings = BookingSettings::for($workspace);
        $url = fn (mixed $name) => is_string($name) && BookingImages::validName($name) ? self::base($key).'/reservar/i/'.$name : null;

        return array_filter(['logo' => $url($settings['logo']), 'cover' => $url($settings['cover'])]) + ['cover' => null];
    }

    /** @return array<string, string> personas que atienden el servicio (ID público ⇒ nombre), si hay más de una */
    private function staffOptions(?BookingService $service): array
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

    /** @return array{0: Workspace, 1: Appointment}|Response */
    private function appointment(Request $request, string $key, string $token, int $perMinute): array|Response
    {
        $ctx = $this->public->resolve($key);
        if ($ctx === null || ! preg_match(ManageToken::PATTERN, $token)) {
            return $this->public->missing(null);
        }
        if ($this->public->limited($request, 'manage', $perMinute)) {
            return $this->public->missing($ctx[0], 429);
        }
        $appointment = ManageToken::find($ctx[0]->id, $token);

        return $appointment === null ? $this->public->missing($ctx[0]) : [$ctx[0], $appointment];
    }

    /**
     * Las respuestas a las preguntas del servicio: obligatorias, de la lista si son de opciones y de 500 letras.
     *
     * @return array{0: list<array{id: string, label: string, value: string}>, 1: array<string, string>}
     */
    private static function answers(BookingService $service, mixed $input): array
    {
        $input = is_array($input) ? $input : [];
        $answers = [];
        $errors = [];
        foreach ($service->questionList() as $q) {
            $value = self::clean($input[$q['id']] ?? null);
            if ($value === null) {
                if ($q['required']) {
                    $errors['answers.'.$q['id']] = __('Responde esta pregunta.');
                }

                continue;
            }
            if (mb_strlen($value) > 500) {
                $errors['answers.'.$q['id']] = __('Escribe máximo 500 caracteres.');
            } elseif ($q['type'] === 'select' && ! in_array($value, $q['options'], true)) {
                $errors['answers.'.$q['id']] = __('Elige una de las opciones.');
            } else {
                $answers[] = ['id' => $q['id'], 'label' => $q['label'], 'value' => $value];
            }
        }

        return [$answers, $errors];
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

    /** «Agregar a Google Calendar» sin conectar nada: el enlace de plantilla de evento de Google. */
    public static function googleCalendarUrl(string $title, CarbonImmutable $start, CarbonImmutable $end, string $details, string $location): string
    {
        $fmt = fn (CarbonImmutable $at) => $at->utc()->format('Ymd\THis\Z');

        return 'https://calendar.google.com/calendar/render?'.http_build_query([
            'action' => 'TEMPLATE', 'text' => $title, 'dates' => $fmt($start).'/'.$fmt($end), 'details' => $details, 'location' => $location,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** «Agregar a Outlook» (Outlook.com y Microsoft 365 personal): el enlace para crear el evento. */
    public static function outlookCalendarUrl(string $title, CarbonImmutable $start, CarbonImmutable $end, string $details, string $location): string
    {
        $fmt = fn (CarbonImmutable $at) => $at->utc()->format('Y-m-d\TH:i:s\Z');

        return 'https://outlook.live.com/calendar/0/deeplink/compose?'.http_build_query([
            'path' => '/calendar/action/compose', 'rru' => 'addevent', 'subject' => $title,
            'startdt' => $fmt($start), 'enddt' => $fmt($end), 'body' => $details, 'location' => $location,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * El WhatsApp del negocio con un mensaje listo (el número conectado o el de Tu negocio), o null si no tiene.
     * Corre dentro del contexto del espacio de trabajo.
     */
    public static function whatsappUrl(Workspace $workspace, string $text): ?string
    {
        $digits = WhatsAppNumber::digits($workspace, WhatsAppNumber::account(null));

        return $digits !== null ? 'https://wa.me/'.$digits.'?text='.rawurlencode($text) : null;
    }

    /** El lugar para el calendario: el negocio y cómo es la cita, con la dirección o el enlace (de su reunión) si los hay. */
    private static function where(string $business, ?BookingService $service, ?Appointment $appointment = null): string
    {
        $detail = $appointment !== null ? MeetingLinks::detail($appointment, $service) : $service?->locationDetail();

        return $business.' ('.__('booking.location.'.($service->location ?? 'onsite')).')'.($detail !== null ? ' · '.$detail : '');
    }

    private static function ok(Request $request): ?string
    {
        $ok = $request->query('ok');

        return in_array($ok, ['nueva', 'confirmada', 'cancelada', 'reprogramada'], true) ? $ok : null;
    }

    private static function redirect(mixed $url): ?string
    {
        return is_string($url) && str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : null;
    }

    /** @throws InvalidArgumentException */
    private static function instant(mixed $value): CarbonImmutable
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

    private static function money(string $amount, string $currency): string
    {
        $decimals = in_array($currency, ['COP'], true) ? 0 : 2;

        return '$'.number_format((float) $amount, $decimals, ',', '.').' '.$currency;
    }

    /** @return array{0: string, 1: string|null} */
    private static function splitName(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name), 2) ?: [''];

        return [(string) $parts[0], isset($parts[1]) && $parts[1] !== '' ? $parts[1] : null];
    }

    private static function clean(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '');

        return $value === '' ? null : $value;
    }

    private static function aid(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[0-9a-f-]{36}$/i', $value) ? strtolower($value) : null;
    }

    /** @return array<string, string> origen del lead: UTM y clics de anuncios que traía el enlace */
    private static function source(Request $request): array
    {
        $out = ['channel' => 'booking_page'];
        foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'gclid', 'fbclid', 'ttclid'] as $field) {
            $value = $request->input($field);
            if (is_string($value) && $value !== '') {
                $out[$field] = mb_substr($value, 0, 200);
            }
        }

        return $out;
    }

    /** @return list<array{0: string, 1: string}> campos que viajan de una vista a la otra (UTM, aid y la vista previa) */
    private static function carryFields(Request $request, bool $preview = false): array
    {
        $out = [];
        foreach (self::CARRY as $field) {
            $value = $request->input($field);
            if (is_string($value) && $value !== '') {
                $out[] = [$field, mb_substr($value, 0, 200)];
            }
        }
        if ($preview) {
            $out[] = ['vista', (string) $request->query('vista')];
        }

        return $out;
    }

    /**
     * @param  list<array{0: string, 1: string}>  $carry
     * @param  array<string, string|null>  $extra
     */
    private static function query(array $carry, array $extra = []): string
    {
        $params = array_filter(array_merge(array_column($carry, 1, 0), $extra), fn ($v) => $v !== null && $v !== '');

        return $params === [] ? '' : '?'.http_build_query($params);
    }

    /**
     * @param  array<string, array<int, string>>  $errors
     * @return array<string, string>
     */
    private static function flat(array $errors): array
    {
        return array_map(fn (array $e) => (string) ($e[0] ?? ''), $errors);
    }
}
