<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http\Public;

use App\Domain\Bookings\Access\BookingVisitor;
use App\Domain\Bookings\Actions\ScheduleAppointment;
use App\Domain\Bookings\Data\BookingRequest;
use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Exceptions\BookingNotAllowed;
use App\Domain\Bookings\Exceptions\PaymentLinkFailed;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Bookings\Packages\PackageCatalog;
use App\Domain\Bookings\Packages\PackageTexts;
use App\Domain\Bookings\Rules\BookingDecision;
use App\Domain\Bookings\Rules\BookingRules;
use App\Domain\Bookings\Support\BookingImages;
use App\Domain\Bookings\Support\BookingPagePreview;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Bookings\Support\SameBooking;
use App\Domain\Bookings\Support\SlotFinder;
use App\Domain\Bookings\Support\SlotTaken;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Net\BotSignals;
use App\Support\Net\ClientIp;
use App\Support\Net\FormStamp;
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
 * límite por IP. Los horarios salen de `SlotFinder` en la zona horaria del negocio y `ScheduleAppointment` vuelve a
 * revisar el horario dentro de la transacción. Con `?vista={token}` pinta los ajustes sin guardar del panel
 * (`BookingPagePreview`) y no agenda.
 *
 * Reglas (0.79.0, docs/diseno/acciones-chat-citas-pago.md §8.9): solo salen los servicios que `BookingRules` ofrece a
 * cualquiera; uno para algunas personas responde igual que uno que no existe, y nada de lo que alguien escribe dice si ya es
 * cliente. Con un enlace personal (`/reservar/mi/{token}`) la página sabe quién es: lo suyo, sin pedirle sus datos.
 */
final class BookingPageController
{
    public function __construct(
        private readonly BookingEntry $entry,
        private readonly PublicBooking $public,
        private readonly SlotFinder $finder,
        private readonly BookingPageParts $parts,
        private readonly BookingTicket $ticket,
        private readonly UnpaidHolds $unpaid,
        private readonly PackageCards $packages,
    ) {}

    /** GET /p/{key}/reservar — los servicios del negocio (con uno solo, ese) */
    public function index(Request $request, string $key): Response
    {
        return $this->entry->visit($request, $key, null, fn (Workspace $workspace, BookingVisitor $visitor): Response => $this->services($request, $workspace, $key, $visitor));
    }

    /** GET /p/{key}/reservar/{slug}?mes=Y-m&dia=Y-m-d&hora=ISO&persona=sf_… */
    public function show(Request $request, string $key, string $slug): Response
    {
        return $this->entry->visit($request, $key, null, fn (Workspace $workspace, BookingVisitor $visitor): Response => $this->service($request, $workspace, $key, $slug, $visitor));
    }

    /** GET /p/{key}/reservar/mi/{token} — con su enlace personal (0.79.0): lo que puede agendar, sin escribir sus datos */
    public function mine(Request $request, string $key, string $token): Response
    {
        return $this->entry->visit($request, $key, $token, fn (Workspace $workspace, BookingVisitor $visitor): Response => $this->services($request, $workspace, $key, $visitor));
    }

    /** GET /p/{key}/reservar/mi/{token}/{slug} */
    public function mineShow(Request $request, string $key, string $token, string $slug): Response
    {
        return $this->entry->visit($request, $key, $token, fn (Workspace $workspace, BookingVisitor $visitor): Response => $this->service($request, $workspace, $key, $slug, $visitor));
    }

    /** POST /p/{key}/reservar/{slug} (formulario) */
    public function store(Request $request, string $key, string $slug): Response
    {
        return $this->entry->visit($request, $key, null, fn (Workspace $workspace, BookingVisitor $visitor, ?Site $site): Response => $this->book($request, $workspace, $site, $key, $slug, $visitor), 'book', 10);
    }

    /** POST /p/{key}/reservar/mi/{token}/{slug} */
    public function mineStore(Request $request, string $key, string $token, string $slug): Response
    {
        return $this->entry->visit($request, $key, $token, fn (Workspace $workspace, BookingVisitor $visitor, ?Site $site): Response => $this->book($request, $workspace, $site, $key, $slug, $visitor), 'book', 10);
    }

    private function services(Request $request, Workspace $workspace, string $key, BookingVisitor $visitor): Response
    {
        $preview = ! $visitor->known() && BookingPagePreview::apply($workspace, $request->query('vista'));
        $settings = BookingSettings::for($workspace);
        if (! $settings['enabled'] && ! $preview) {
            return $this->public->missing($workspace);
        }
        // Con su enlace también ve lo que ya usó, con el porqué; a cualquiera solo le sale lo que puede agendar.
        $offered = app(BookingRules::class)->offered($workspace, $visitor->contact, $visitor->identity(), $visitor->place());
        $rows = array_values(array_filter($offered, fn (array $r) => $r['decision']->allowed || ($visitor->known() && $r['decision']->reason === 'max_reached')));
        $carry = BookingContactForm::carry($request, $preview);
        // Los paquetes que se venden aquí (0.83.0) y, con su enlace, los suyos. Sin paquetes, la página queda como siempre.
        $packages = $this->packages->forSale($workspace, $key, $visitor, $carry);
        $ask = $visitor->known() ? ['askUrl' => null] : BookingEntry::ask($key);
        if ($rows === [] && $packages === []) {
            // Solo tiene servicios para algunas personas: se ofrece pedir el enlace.
            return $ask['askUrl'] !== null
                ? $this->public->view('bookings.access', $workspace, $this->parts->brand($workspace, $key) + ['step' => 'ask', 'preview' => $preview, 'error' => null,
                    'action' => $ask['askUrl'], 'backUrl' => null, 'stamp' => FormStamp::issue(self::stampScope($workspace))] + $ask)
                : $this->public->missing($workspace);
        }
        if ($preview && $rows !== [] && $request->query('paso') === 'confirmacion') {
            return $this->sample($workspace, $key, $rows[0]['service']);
        }
        // Con uno solo va directo a ese, salvo que también se venda un paquete que no lo incluye: ahí no saldría.
        if (count($rows) === 1 && ! $visitor->known() && ! $this->sellsOthers($workspace, $rows[0]['service'], count($packages))) {
            return $this->page($request, $workspace, $key, $rows[0]['service'], $rows[0]['decision'], $visitor, [], [], 200, $preview);
        }

        return $this->public->view('bookings.services', $workspace, $this->parts->brand($workspace, $key) + [
            'settings' => $settings,
            'preview' => $preview,
            'visitor' => $visitor,
            'packages' => $packages,
            'mine' => $this->packages->mine($workspace, $key, $visitor, $offered),
            'services' => array_map(fn (array $r) => [
                'name' => $r['service']->name, 'description' => $r['service']->description, 'duration' => $r['service']->duration_min,
                'price' => BookingPageParts::price($workspace, $r['service'], $settings, $r['decision']),
                'location' => Str::ucfirst((string) __('booking.location.'.$r['service']->location)), 'location_kind' => $r['service']->location,
                'color' => $r['service']->color,
                'url' => $r['decision']->allowed ? BookingPageParts::base($key).$visitor->path($r['service']->slug).BookingPageParts::query($carry) : null,
            ], $rows),
        ] + $ask);
    }

    /** ¿Se vende algún paquete que no incluye este servicio? */
    private function sellsOthers(Workspace $workspace, BookingService $service, int $all): bool
    {
        return $all > 0 && count(app(PackageCatalog::class)->offered($workspace, 'page', $service)) < $all;
    }

    /** Un servicio que esta persona no puede agendar aquí responde lo mismo que uno que no existe. */
    private function service(Request $request, Workspace $workspace, string $key, string $slug, BookingVisitor $visitor): Response
    {
        $preview = ! $visitor->known() && BookingPagePreview::apply($workspace, $request->query('vista'));
        $service = BookingService::query()->where('slug', $slug)->first();
        $decision = $service !== null ? app(BookingRules::class)->decide($workspace, $service, $visitor->contact, $visitor->identity(), $visitor->place()) : null;
        if ($service === null || $decision === null || ! $decision->allowed || (! BookingSettings::for($workspace)['enabled'] && ! $preview)) {
            return $this->refused($workspace, $key, $visitor, $decision);
        }
        if ($preview && $request->query('paso') === 'confirmacion') {
            return $this->sample($workspace, $key, $service);
        }

        return $this->page($request, $workspace, $key, $service, $decision, $visitor, [], [], 200, $preview);
    }

    /** Con su enlace, un segundo toque a «Agendar» abre la cita que ya quedó, aunque con ella haya llegado al máximo (0.84.0). */
    private function sentAgain(Request $request, string $key, ?BookingService $service, ?BookingDecision $decision, BookingVisitor $visitor): ?Response
    {
        if ($service === null || $visitor->contact === null || $decision?->reason !== 'max_reached') {
            return null;
        }
        try {
            $same = SameBooking::of($service, BookingPageParts::instant($request->input('start')), $visitor->contact->id, new BookingRequest($visitor->identity(), 'page'));
        } catch (InvalidArgumentException) {
            return null;
        }

        return $same !== null ? self::booked($key, (string) $same->manage_token) : null;
    }

    /** Con su enlace, lo que ya usó vuelve a su lista, que lo explica; lo demás no existe. */
    private function refused(Workspace $workspace, string $key, BookingVisitor $visitor, ?BookingDecision $decision): Response
    {
        return $visitor->known() && $decision?->reason === 'max_reached' ? self::redirect(BookingPageParts::base($key).$visitor->path()) : $this->public->missing($workspace);
    }

    private function book(Request $request, Workspace $workspace, ?Site $site, string $key, string $slug, BookingVisitor $visitor): Response
    {
        $settings = BookingSettings::for($workspace);
        $service = BookingService::query()->where('slug', $slug)->first();
        $decision = $service !== null ? app(BookingRules::class)->decide($workspace, $service, $visitor->contact, $visitor->identity(), $visitor->place()) : null;
        if ($service === null || $decision === null || ! $decision->allowed || ! $settings['enabled']) {
            return $this->sentAgain($request, $key, $service, $decision, $visitor) ?? $this->refused($workspace, $key, $visitor, $decision);
        }
        $again = fn (array $errors, array $old, int $status): Response => $this->page($request, $workspace, $key, $service, $decision, $visitor, $errors, $old, $status);
        // Señales de persona (0.67.0, B7): el campo trampa lleno vuelve al calendario sin reservar ni avisar a nadie; sin
        // sello (una página vieja o un robot que publica directo), se vuelven a pedir los datos. Un envío más rápido que una
        // persona también los pide, con lo que escribió (0.84.0); con su enlace no hay nada que llenar y no se mide el tiempo.
        $age = FormStamp::age(self::stampScope($workspace), $request->input('t'));
        $now = now()->getTimestamp();
        if (BotSignals::trapped($request->all())) {
            return self::redirect(BookingPageParts::base($key).$visitor->path($service->slug));
        }
        if ($age === null) {
            return $again(['form' => __('La página estuvo abierta mucho tiempo. Revisa tus datos y vuelve a enviarlos.')], $request->except('t'), 422);
        }
        if (! $visitor->known() && BotSignals::tooFast($now - $age, $now)) {
            return $again(['form' => BotSignals::tooFastNotice()], $request->all(), 422);
        }
        $validator = Validator::make($request->all(), [
            'start' => ['required', 'date'],
            'persona' => ['nullable', 'string', 'max:40'],
            'notes' => ['nullable', 'string', 'max:500'],
            'answers' => ['nullable', 'array'],
        ] + ($visitor->known() ? [] : BookingContactForm::rules($settings)), [], ['start' => __('horario'), 'notes' => __('nota')] + BookingContactForm::names());
        $errors = $validator->fails() ? BookingContactForm::flat($validator->errors()->toArray()) : [];
        [$answers, $answerErrors] = self::answers($service, $request->input('answers'));
        $errors += $answerErrors;
        if ($errors !== []) {
            return $again($errors, $request->all(), 422);
        }
        $staff = is_string($request->input('persona')) && $request->input('persona') !== '' ? BookingStaff::findByPublicId((string) $request->input('persona')) : null;
        try {
            $start = BookingPageParts::instant($request->input('start'));
        } catch (InvalidArgumentException $e) {
            return $again(['start' => $e->getMessage()], $request->except('start'), 422);
        }
        // Citas nuevas de una misma red al día en este negocio (0.67.0, B7): un robot ya no llena la agenda.
        $daily = 'igr-booking-day:'.$workspace->id.':'.ClientIp::key($request);
        if (RateLimiter::tooManyAttempts($daily, max(1, (int) config('igr-public.forms.bookings_per_network_per_day', 10)))) {
            $response = $again(['form' => __('Recibimos muchas reservas seguidas desde tu conexión. Escríbenos directamente para agendar.')], $request->all(), 429);
            $response->headers->set('Retry-After', (string) RateLimiter::availableIn($daily));

            return $response;
        }
        if ($decision->payment === 'before' && $this->unpaid->networkBlocked($workspace, $request)) {
            return $again(['form' => __('Escríbenos para agendar.')], $request->all(), 429);
        }
        // Con los datos que alguien escribió no se dice si esa persona ya nos conoce, cuántas citas tiene ni qué ha usado.
        $neutral = __('No pudimos agendar con esos datos. Si ya tienes una cita con nosotros, cámbiala desde su enlace; si no, escríbenos y te ayudamos.');
        try {
            $contact = $visitor->contact ?? BookingContactForm::capture($request, $workspace, $site, $settings);
            $schedule = app(ScheduleAppointment::class);
            $ask = new BookingRequest(
                identity: $visitor->identity(), channel: 'page', staffId: $staff?->id, notes: $settings['ask_notes'] ? BookingContactForm::clean($request->input('notes')) : null,
                answers: $answers, source: self::source($request), siteId: $site?->id, submission: (string) $request->input('t'),
            );
            // Un doble toque, o enviarlo otra vez porque la respuesta no llegó, es la misma cita (0.84.0): no cuenta para los límites.
            $same = $schedule->already($service, $start, $contact, $ask);
            if ($same !== null) {
                return self::booked($key, (string) $same->manage_token);
            }
            // Citas por venir de la misma persona (su WhatsApp o su correo): más que esto es alguien usando el dato
            // de otro o llenando la agenda (0.67.0, B7).
            if (! $visitor->known() && Appointment::query()->where('contact_id', $contact->id)->whereIn('status', Appointment::ACTIVE)->where('starts_at', '>', now())->count()
                >= max(1, (int) config('igr-public.forms.bookings_per_destination', 3))) {
                return $again(['form' => $neutral], $request->all(), 422);
            }
            if ($decision->payment === 'before' && $this->unpaid->personBlocked($contact)) {
                return $again(['form' => $visitor->known() ? __('Escríbenos para agendar.') : $neutral], $request->all(), 422);
            }
            $outcome = $schedule->handle($workspace, $service, $start, $contact, $ask);
        } catch (InvalidArgumentException $e) {
            return $again([$visitor->known() ? 'form' : 'phone' => $e->getMessage()], $request->all(), 422);
        } catch (SlotTaken $e) {
            // Vuelve al calendario de ese día con el aviso: el horario se lo llevó alguien más.
            $request->query->set('dia', $start->setTimezone($workspace->timezone ?: 'America/Bogota')->format('Y-m-d'));

            return $again(['start' => $e->getMessage()], $request->except('start'), 409);
        } catch (BookingNotAllowed $e) {
            $package = $e->decision->lastPackage();
            if ($package !== null && in_array($e->decision->reason, ['package_expires', 'package_used'], true)) {
                // Es de su paquete (0.83.0): se le dice hasta cuándo puede agendar o que ya no le quedan sesiones.
                return $again($e->decision->reason === 'package_expires' ? ['start' => PackageTexts::tooLate($workspace, $package)] : ['form' => __('Ya usaste todas tus sesiones.')], $request->except('start'), 422);
            }

            return $e->decision->reason === 'max_reached' && ! $visitor->known() ? $again(['form' => $neutral], $request->all(), 422)
                : $this->refused($workspace, $key, $visitor, $e->decision);
        } catch (BookingBusy) {
            return $again(['form' => __('Hay varias reservas a la vez. Inténtalo de nuevo.')], $request->all(), 409);
        } catch (PaymentLinkFailed) {
            return $again(['form' => __('No pudimos abrir el pago. Inténtalo de nuevo en unos minutos o escríbenos.')], $request->all(), 503);
        }
        RateLimiter::hit($daily, 86400);
        if ($outcome->hold !== null) {
            $this->unpaid->remember($workspace, $request, $outcome->hold);
        }

        // La confirmación solo nombra los canales de los datos que escribió: lo demás diría que esa persona ya es cliente.
        TypedContact::remember($workspace, $outcome->manageToken(), $visitor->known() ? TypedContact::ALL : BookingContactForm::typed($request));

        return $outcome->kind === 'booked' ? self::booked($key, $outcome->manageToken()) : self::redirect(BookingPageParts::base($key).'/cita/'.$outcome->manageToken());
    }

    private static function booked(string $key, string $token): Response
    {
        return self::redirect(BookingPageParts::base($key).'/cita/'.$token.'?ok=nueva');
    }

    private static function redirect(string $url): Response
    {
        return redirect()->to($url, 303)->withHeaders(['Cache-Control' => 'no-store, private']);
    }

    /** El alcance del sello de tiempo del formulario de reserva: el negocio. */
    public static function stampScope(Workspace $workspace): string
    {
        return 'booking|'.$workspace->id;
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
    private function page(Request $request, Workspace $workspace, string $key, BookingService $service, BookingDecision $decision, BookingVisitor $visitor, array $errors, array $old, int $status = 200, bool $preview = false): Response
    {
        $settings = BookingSettings::for($workspace);
        $tz = $workspace->timezone ?: 'America/Bogota';
        $carry = BookingContactForm::carry($request, $preview);
        $selfUrl = BookingPageParts::base($key).$visitor->path($service->slug);
        $staffOptions = $this->parts->staffOptions($service);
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
            $chosen = is_string($wanted) && $wanted !== '' && ! isset($errors['start']) ? BookingPageParts::instant($wanted) : null;
        } catch (InvalidArgumentException $e) {
            $errors['start'] ??= $e->getMessage();
        }
        $after = $decision->payment === 'before' ? CarbonImmutable::now()->addMinutes($decision->holdMinutes) : null;
        // Con un paquete (0.83.0) no se ofrecen fechas para las que ya no sirve.
        $until = $decision->bookableUntil();
        $package = $decision->lastPackage();
        if ($chosen !== null && ! $posted && $until !== null && $package !== null && $chosen->isAfter($until)) {
            $errors['start'] = PackageTexts::tooLate($workspace, $package);
            $chosen = null;
        }
        if ($chosen !== null && ! $posted && ($this->finder->freeAt($workspace, $service, $chosen, $staff?->id) === false || ($after !== null && $chosen->lessThanOrEqualTo($after)))) {
            $request->query->set('dia', $chosen->setTimezone($tz)->format('Y-m-d'));
            $errors['start'] = __('Ese horario ya no está disponible. Elige otro.');
            $chosen = null;
        }

        $data = $this->parts->brand($workspace, $key) + [
            'settings' => $settings,
            'preview' => $preview,
            'service' => $this->parts->serviceCard($workspace, $service, $settings, $decision),
            'servicesUrl' => $visitor->known() || $this->hasMore($workspace, $service) ? BookingPageParts::base($key).$visitor->path().BookingPageParts::query($carry) : null,
            // Los paquetes que incluyen este servicio (0.83.0) y lo que le queda del que va a usar.
            'packages' => $decision->payment === 'package' ? [] : $this->packages->forSale($workspace, $key, $visitor, $carry, $service),
            'packageNote' => $decision->package() !== null ? implode(' ', array_filter([PackageTexts::left($decision->package()), PackageTexts::expires($workspace, $decision->package())])) : null,
            'who' => $visitor->known() ? $visitor->who() : null,
            'payment' => BookingPageParts::payment($service, $decision),
            'errors' => $errors,
            'old' => $old,
            'carry' => $carry,
            'persona' => $staff?->publicId(),
            'staffName' => $staff?->name,
        ] + ($visitor->known() ? ['askUrl' => null] : BookingEntry::ask($key));
        if ($chosen === null) {
            return $this->public->view('bookings.page', $workspace, $data + ['step' => 'pick']
                + $this->parts->picker($request, $workspace, $service, $staff, $staffOptions, $selfUrl, $carry, after: $after, until: $until, tooLate: $package !== null ? PackageTexts::noneBefore($workspace, $package) : null), $status);
        }

        $end = $chosen->addMinutes($service->duration_min);
        $localDay = $chosen->setTimezone($tz)->format('Y-m-d');

        return $this->public->view('bookings.page', $workspace, $data + [
            'step' => 'details',
            'action' => $selfUrl,
            'start' => $chosen->toIso8601ZuluString(),
            'chosenDay' => Str::ucfirst(PublicBooking::day($chosen, $tz)),
            'chosenTime' => PublicBooking::time($chosen, $tz).' – '.PublicBooking::time($end, $tz),
            'changeUrl' => $selfUrl.BookingPageParts::query($carry, ['mes' => substr($localDay, 0, 7), 'dia' => $localDay, 'persona' => $staff?->publicId()]),
            'questions' => $service->questionList(),
            'consents' => $visitor->known() ? [] : BookingContactForm::consents($workspace, $settings), // con su enlace no se vuelven a pedir
            'stamp' => FormStamp::keep(self::stampScope($workspace), $old['t'] ?? null),
        ], $status);
    }

    /** ¿Hay más de un servicio que cualquiera pueda agendar en la página, o un paquete que no incluye este (0.83.0)? */
    private function hasMore(Workspace $workspace, BookingService $service): bool
    {
        return count(array_filter(app(BookingRules::class)->offered($workspace, null, 'typed', 'page'), fn (array $r) => $r['decision']->allowed)) > 1
            || $this->sellsOthers($workspace, $service, count(app(PackageCatalog::class)->offered($workspace, 'page')));
    }

    /** La confirmación de muestra para la vista previa del panel (`?vista=…&paso=confirmacion`). */
    private function sample(Workspace $workspace, string $key, BookingService $service): Response
    {
        return $this->public->view('bookings.manage', $workspace, $this->parts->brand($workspace, $key) + $this->ticket->sample($workspace, $service));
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
            $value = BookingContactForm::clean($input[$q['id']] ?? null);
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
}
