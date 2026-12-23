<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http;

use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Bookings\Actions\HandOverAppointments;
use App\Domain\Bookings\Actions\ScheduleAppointment;
use App\Domain\Bookings\Balance\BalancePresenter;
use App\Domain\Bookings\Calendars\CalendarSwitch;
use App\Domain\Bookings\Calendars\MeetingLinks;
use App\Domain\Bookings\Calendars\StaffCalendar;
use App\Domain\Bookings\Data\BookingRequest;
use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Exceptions\BookingNotAllowed;
use App\Domain\Bookings\Exceptions\PaymentLinkFailed;
use App\Domain\Bookings\Google\BusyTimes;
use App\Domain\Bookings\Google\GoogleCalendar;
use App\Domain\Bookings\Holds\HoldPresenter;
use App\Domain\Bookings\Holds\RefundPolicy;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingAvailability;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Packages\PackagePresenter;
use App\Domain\Bookings\Queries\AgendaCalendar;
use App\Domain\Bookings\Queries\AgendaFilters;
use App\Domain\Bookings\Support\AgendaHours;
use App\Domain\Bookings\Support\BookingImages;
use App\Domain\Bookings\Support\BookingPagePreview;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Bookings\Support\SlotFinder;
use App\Domain\Bookings\Support\SlotTaken;
use App\Domain\Connections\Providers\MicrosoftProvider;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Money\Decimal;
use App\Support\Tenancy\CurrentWorkspace;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Agenda de citas en el panel (M18). Ver la agenda y mover citas: `useLeads`;
 * configurar personas, horarios y ajustes: `manageServices`. Los servicios van en `BookingServiceController` (0.79.0).
 */
final class BookingController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /** GET bookings — ajustes, servicios, personas, horarios y la página de reservas */
    public function overview(): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $ws = $this->current->get();
        $hours = AgendaHours::of($ws);
        $upcoming = HandOverAppointments::upcoming()->whereNotNull('staff_id')->groupBy('staff_id')->selectRaw('staff_id, COUNT(*) AS n')->pluck('n', 'staff_id');

        return response()->json([
            'settings' => BookingSettings::for($ws),
            'images' => self::images($ws),
            'images_supported' => BookingImages::supported(),
            'page_url' => BookingSettings::pageUrl($ws),
            'page_qr' => self::qr(BookingSettings::pageUrl($ws)),
            // La misma página servida por el hub, para la vista previa del panel (un dominio propio no se deja enmarcar aquí).
            'preview_url' => self::previewUrl($ws),
            'google_configured' => GoogleCalendar::configured(),
            // Qué calendarios se pueden conectar (0.60.0): Google para Meet y Microsoft para Teams.
            'calendars' => StaffCalendar::available(),
            // Para la empresa que exige que un administrador apruebe la app de Microsoft (0.69.7).
            'microsoft_admin_consent_url' => Gate::allows('ws.manageServices') ? MicrosoftProvider::adminConsentUrl() : null,
            'can_manage' => Gate::allows('ws.manageServices'),
            'timezone' => $ws->timezone,
            'services' => BookingService::query()->orderBy('name')->get()->map(fn (BookingService $s) => BookingServiceController::service($s))->values(),
            // `upcoming` (0.78.0): cuántas citas tiene por atender, para preguntar quién las recibe al quitarla.
            'staff' => BookingStaff::query()->orderBy('name')->get()->map(fn (BookingStaff $s) => self::staff($s) + ['upcoming' => (int) ($upcoming[$s->id] ?? 0)])->values(),
            // El que rige (0.84.0): sin otro para las citas, la semana del negocio es la de Tu negocio, con las fechas especiales de la agenda.
            'availability' => array_map(fn (BookingAvailability $a) => [
                'staff_id' => $a->staff_id !== null ? PrefixedId::encode('sf', $a->staff_id) : null,
                'weekday' => $a->weekday, 'start' => substr((string) $a->start_time, 0, 5), 'end' => substr((string) $a->end_time, 0, 5),
                'exceptions' => $a->exceptions ?? [],
            ], [...$hours->business, ...array_merge(...array_values($hours->people))]),
            'hours' => $hours->resource(),
        ]);
    }

    /** GET bookings/hours — si las citas usan otro horario que el de Tu negocio, y cuál (0.84.0): lo dice Tu negocio junto al suyo */
    public function hours(): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $hours = AgendaHours::of($this->current->get(), []);

        return response()->json(['own' => $hours->own, 'differs' => $hours->differs(), 'text' => $hours->text(), 'in_use' => AgendaHours::inUse()]);
    }

    /** PUT bookings/settings */
    public function settings(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $data = $request->validate(BookingSettings::rules());
        $ws = $this->current->get();
        $event = BookingSettings::calendarEvent($ws);
        BookingSettings::save($ws, $data);
        if (($data['calendar_event'] ?? $event) !== $event) {
            // Los datos del cliente entran o salen de los eventos que ya están en los calendarios, sin invitar a nadie (0.80.0).
            BookingStaff::query()->get()->filter(fn (BookingStaff $s) => $s->calendarStatus() === 'ok')->each(fn (BookingStaff $s) => app(CalendarSwitch::class)->arrive($s));
        }
        $this->audit->handle('bookings.settings_updated', null, ['fields' => array_keys($data)], $ws->id);

        return response()->json(['settings' => BookingSettings::for($ws->refresh()), 'images' => self::images($ws)]);
    }

    /**
     * POST bookings/page-preview — la vista previa en vivo con los ajustes sin guardar (30 minutos). Devuelve la
     * dirección de la página servida por el hub con `?vista={token}`: ahí no se agenda nada.
     */
    public function pagePreview(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $data = $request->validate(BookingSettings::rules());
        $ws = $this->current->get();
        $token = BookingPagePreview::put($ws, array_replace(BookingSettings::for($ws), $data));

        return response()->json(['token' => $token, 'url' => self::previewUrl($ws).'?vista='.$token]);
    }

    /** POST bookings/page/images {kind: logo|cover, file} — el logo o la portada de la página de reservas */
    public function uploadImage(Request $request, BookingImages $images): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $data = $request->validate([
            'kind' => ['required', Rule::in(BookingImages::KINDS)],
            'file' => ['required', 'file', 'max:'.(int) config('igr-capture.images.max_kb', 5120)],
        ]);
        $ws = $this->current->get();
        $kind = (string) $data['kind'];
        try {
            $name = $images->store($ws, $request->file('file'), $kind);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }
        $old = BookingSettings::for($ws)[$kind] ?? null;
        $images->delete($ws, is_string($old) ? $old : null);
        BookingSettings::save($ws, [$kind => $name]);
        $this->audit->handle('bookings.image_uploaded', null, ['kind' => $kind], $ws->id);

        return response()->json(['settings' => BookingSettings::for($ws->refresh()), 'images' => self::images($ws)]);
    }

    /** DELETE bookings/page/images/{kind} */
    public function deleteImage(string $kind, BookingImages $images): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        abort_unless(in_array($kind, BookingImages::KINDS, true), 404);
        $ws = $this->current->get();
        $old = BookingSettings::for($ws)[$kind] ?? null;
        $images->delete($ws, is_string($old) ? $old : null);
        BookingSettings::save($ws, [$kind => null]);

        return response()->json(['settings' => BookingSettings::for($ws->refresh()), 'images' => self::images($ws)]);
    }

    /** POST bookings/staff · PATCH bookings/staff/{staff} */
    public function saveStaff(Request $request, ?string $staff = null): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $model = $staff !== null ? (BookingStaff::findByPublicId($staff) ?? abort(404)) : new BookingStaff;
        $data = $request->validate([
            'name' => [$model->exists ? 'sometimes' : 'required', 'string', 'max:120'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'], 'timezone' => ['sometimes', 'timezone:all'],
            'color' => ['sometimes', 'nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'user_id' => ['sometimes', 'nullable', 'string', 'max:40'], 'active' => ['sometimes', 'boolean'],
        ]);
        if (array_key_exists('user_id', $data) && $data['user_id'] !== null) {
            $userId = PrefixedId::decode('usr', (string) $data['user_id']) ?? (string) $data['user_id'];
            $member = DB::table('workspace_user')->where('workspace_id', $this->current->id())->where('user_id', $userId)->exists();
            if (! $member) {
                throw ValidationException::withMessages(['user_id' => __('Esa persona no es del equipo de este espacio de trabajo.')]);
            }
            $data['user_id'] = $userId;
        }
        if (! $model->exists) {
            $data += ['workspace_id' => $this->current->id(), 'timezone' => $this->current->get()->timezone ?: 'America/Bogota'];
        }
        $model->fill($data)->save();
        $this->audit->handle($staff === null ? 'booking_staff.created' : 'booking_staff.updated', $model, ['fields' => array_keys($data)], $this->current->id());

        return response()->json(self::staff($model->refresh()), $staff === null ? 201 : 200);
    }

    /**
     * DELETE bookings/staff/{staff}?move_to= — se desactiva. Con `move_to` (0.78.0) sus citas que vienen pasan a esa
     * persona y se dice cuáles no se pudieron; sin él, siguen a su nombre y se cambian una por una en la agenda.
     */
    public function deleteStaff(Request $request, string $staff, HandOverAppointments $handOver): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $model = BookingStaff::findByPublicId($staff) ?? abort(404);
        $moveTo = $request->validate(['move_to' => ['nullable', 'string', 'max:40']])['move_to'] ?? null;
        $result = null;
        if ($moveTo !== null) {
            $to = BookingStaff::findByPublicId((string) $moveTo) ?? abort(404);
            if (! $to->active || $to->id === $model->id) {
                throw ValidationException::withMessages(['move_to' => __('Elige a otra persona de tu agenda.')]);
            }
            $userId = $request->user()?->getAuthIdentifier();
            $result = $handOver->handle($this->current->get(), $model, $to, is_string($userId) ? $userId : null);
        }
        if ($model->calendarConnected()) {
            app(StaffCalendar::class)->disconnect($model);  // también revoca la conexión común de esa persona
        }
        $model->forceFill(['active' => false, 'calendar' => null])->save();
        $this->audit->handle('booking_staff.deactivated', $model, $result !== null ? ['moved' => $result['moved'], 'left' => count($result['left'])] : [], $this->current->id());
        if ($result === null) {
            return response()->json(null, 204);
        }
        $rows = array_column($result['left'], 'appointment');
        $services = BookingService::query()->whereIn('id', array_map(fn (Appointment $a) => $a->service_id, $rows))->get()->keyBy('id');
        $contacts = Contact::query()->whereIn('id', array_map(fn (Appointment $a) => $a->contact_id, $rows))->get()->keyBy('id');

        return response()->json(['moved' => $result['moved'], 'left' => array_map(fn (array $l) => ['reason' => $l['reason']]
            + self::appointment($l['appointment'], $contacts->get($l['appointment']->contact_id), $services->get($l['appointment']->service_id)), $result['left'])]);
    }

    /** POST bookings/staff/{staff}/google — URL para conectar · DELETE para desconectar (la ruta de antes, solo Google) */
    public function google(Request $request, string $staff, StaffCalendar $calendars): JsonResponse
    {
        return $this->calendar($request, $staff, $calendars, 'google');
    }

    /**
     * POST bookings/staff/{staff}/calendar/{google|microsoft} — URL para conectar ese calendario · DELETE
     * bookings/staff/{staff}/calendar — quita el que tenga (0.60.0). Una persona tiene un solo calendario: conectar el
     * otro desconecta el de antes al volver.
     */
    public function calendar(Request $request, string $staff, StaffCalendar $calendars, ?string $provider = null): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $model = BookingStaff::findByPublicId($staff) ?? abort(404);
        if ($request->isMethod('delete')) {
            $from = $model->calendarProvider();
            $calendars->disconnect($model);
            $this->audit->handle('booking_staff.calendar_disconnected', $model, array_filter(['provider' => $from]), $this->current->id());

            return response()->json(self::staff($model->refresh()));
        }
        $provider ??= 'google';
        abort_unless(in_array($provider, StaffCalendar::PROVIDERS, true), 404);
        if (! StaffCalendar::configured($provider)) {
            return response()->json(['message' => $provider === 'microsoft'
                ? __('La conexión con el calendario de Microsoft todavía no está disponible en esta instalación. Escríbenos para activarla.')
                : __('La conexión con Google Calendar todavía no está disponible en esta instalación. Escríbenos para activarla.')], 422);
        }

        try {
            return response()->json(['url' => $calendars->connectUrl($provider, $model, (string) $request->user()?->getAuthIdentifier())]);
        } catch (ConnectionError $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * PUT bookings/availability {staff_id?, rows: [{weekday, start, end}], exceptions: [...]} — reemplaza el horario. Sin
     * franjas, una persona sigue el del negocio y el negocio el de Tu negocio (0.84.0), con las fechas especiales que mande.
     */
    public function availability(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $data = $request->validate([
            'staff_id' => ['nullable', 'string'],
            'rows' => ['present', 'array', 'max:50'], 'rows.*.weekday' => ['required', 'integer', 'between:1,7'],
            'rows.*.start' => ['required', 'date_format:H:i'], 'rows.*.end' => ['required', 'date_format:H:i'],
            'exceptions' => ['sometimes', 'array', 'max:200'], 'exceptions.*.date' => ['required', 'date_format:Y-m-d'],
            'exceptions.*.closed' => ['sometimes', 'boolean'], 'exceptions.*.start' => ['sometimes', 'date_format:H:i'], 'exceptions.*.end' => ['sometimes', 'date_format:H:i'],
        ]);
        $staffId = isset($data['staff_id']) ? (BookingStaff::findByPublicId((string) $data['staff_id'])->id ?? abort(404)) : null;
        foreach ($data['rows'] as $i => $row) {
            if ($row['end'] <= $row['start']) {
                throw ValidationException::withMessages(["rows.{$i}.end" => __('La hora de cierre debe ser después de la de apertura.')]);
            }
        }
        $exceptions = array_values(array_map(fn (array $e) => array_filter([
            'date' => $e['date'], 'closed' => ! empty($e['closed']) ? true : null, 'start' => $e['start'] ?? null, 'end' => $e['end'] ?? null,
        ], fn ($v) => $v !== null), (array) ($data['exceptions'] ?? [])));
        DB::transaction(function () use ($staffId, $data, $exceptions) {
            BookingAvailability::query()->when($staffId === null, fn ($q) => $q->whereNull('staff_id'), fn ($q) => $q->where('staff_id', $staffId))->delete();
            foreach ($data['rows'] as $i => $row) {
                BookingAvailability::query()->create([
                    'workspace_id' => $this->current->id(), 'staff_id' => $staffId, 'weekday' => (int) $row['weekday'],
                    'start_time' => $row['start'], 'end_time' => $row['end'], 'exceptions' => $i === 0 ? $exceptions : null,
                ]);
            }
            if ($staffId === null && $data['rows'] === [] && $exceptions !== []) {
                BookingAvailability::query()->create(['workspace_id' => $this->current->id(), 'staff_id' => null, 'weekday' => 1, 'start_time' => '00:00', 'end_time' => '00:00',
                    'exceptions' => $exceptions, 'dates_only' => true]);
            }
        });
        $this->audit->handle('bookings.availability_updated', null, ['staff' => $data['staff_id'] ?? null, 'rows' => count($data['rows'])], $this->current->id());

        return $this->overview();
    }

    /**
     * GET bookings/slots?service=&date=&days=&staff=&moving= — los horarios para el equipo (0.78.0): también los que un
     * cliente ya no puede tomar por la anticipación o el tope del día, con el motivo en `skips`. `moving` es la cita que
     * se cambia de hora: no cuenta como ocupada.
     */
    public function slots(Request $request, SlotFinder $finder): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $data = $request->validate(['service' => ['required', 'string'], 'date' => ['required', 'date_format:Y-m-d'], 'days' => ['sometimes', 'integer', 'min:1', 'max:31'], 'staff' => ['nullable', 'string'], 'moving' => ['nullable', 'string']]);
        $service = BookingService::findByPublicId((string) $data['service']) ?? abort(404);
        $staff = isset($data['staff']) ? (BookingStaff::findByPublicId((string) $data['staff'])->id ?? abort(404)) : null;
        $ws = $this->current->get();
        $moving = isset($data['moving']) ? (Appointment::findByPublicId((string) $data['moving']) ?? abort(404)) : null;
        if ($moving !== null) {
            $this->guardContact($moving);
            $staff ??= $finder->keeper($service, $moving->staff_id);
        }
        $slots = $finder->forTeam()->ignoring($moving)->slots($ws, $service, CarbonImmutable::parse((string) $data['date'], $ws->timezone ?: 'America/Bogota'), (int) ($data['days'] ?? 7), $staff);

        return response()->json(['data' => array_map(fn (array $s) => [
            'start' => $s['start']->toIso8601ZuluString(), 'end' => $s['end']->toIso8601ZuluString(),
            'staff_id' => $s['staff_id'] !== null ? PrefixedId::encode('sf', $s['staff_id']) : null,
            'skips' => $s['skips'] ?? [],
        ], $slots)]);
    }

    /**
     * GET bookings/appointments?from=&to=&staff=&services=&statuses=&limit= — las citas y las horas apartadas de ese rango (`more`: hay más
     * de las que caben; `statuses`: cuántas de cada estado, 0.84.0) y cuántas hay en cada filtro de pago (0.79.0). Con `payment` (`held` esperando pago, `unplaced` pagó y le
     * falta hora, `refund_due` por devolver, `balance` falta por cobrar, 0.82.0) trae todas las de ese filtro, sin importar la fecha, las más
     * viejas primero.
     */
    public function appointments(Request $request): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $data = $request->validate(['payment' => ['sometimes', 'nullable', Rule::in(['held', 'unplaced', 'refund_due', 'balance'])],
            'from' => ['required_without:payment', 'date'], 'to' => ['required_without:payment', 'date', 'after:from'], 'limit' => ['sometimes', 'integer', 'between:1,1000']] + AgendaFilters::rules());
        $only = $data['payment'] ?? null;
        $filters = AgendaFilters::from($data);
        $limit = (int) ($data['limit'] ?? 1000);
        $from = CarbonImmutable::parse((string) ($data['from'] ?? 'now'))->utc();
        $to = CarbonImmutable::parse((string) ($data['to'] ?? 'now'))->utc();

        $query = $filters->apply(AgendaCalendar::visible(Appointment::query()))->orderBy('starts_at')->orderBy('id')->limit($limit + 1);
        $rows = match ($only) {
            null => $query->whereIn('status', $filters->statuses())->where('starts_at', '>=', $from)->where('starts_at', '<', $to)->get(),
            'refund_due' => $query->where('payment_status', 'refund_due')->get(),
            'balance' => $query->where('balance_due', '>', 0)->get(),
            default => $query->whereRaw('1 = 0')->get(),
        };
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);
        $held = $filters->apply(AgendaCalendar::visible(BookingHold::query()))->orderBy('starts_at')->limit(500);
        $holds = match ($only) {
            null => $filters->shows('pending') ? $held->live()->where('starts_at', '>=', $from)->where('starts_at', '<', $to)->get() : $held->getModel()->newCollection(),
            'held' => $held->live()->get(),
            'unplaced' => $held->where('status', 'unplaced')->get(),
            default => $held->whereRaw('1 = 0')->get(),
        };

        return response()->json([
            'data' => self::many($rows),
            'holds' => HoldPresenter::many($holds),
            'more' => $more,
            'counts' => AgendaCalendar::payments(),
        ] + ($only === null ? ['statuses' => AgendaCalendar::statuses($from, $to, $filters)] : []));
    }

    /**
     * GET bookings/appointment-days?from=&to=&staff=&services=&statuses=&top= — cuántas citas y horas apartadas hay cada día del negocio
     * (0.84.0): los puntos del calendario chico y, con `top`, la vista del mes con las primeras de cada día.
     */
    public function days(Request $request): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $data = $request->validate(['from' => ['required', 'date'], 'to' => ['required', 'date', 'after:from'], 'top' => ['sometimes', 'integer', 'between:0,5']] + AgendaFilters::rules());
        $from = CarbonImmutable::parse((string) $data['from'])->utc();
        $to = CarbonImmutable::parse((string) $data['to'])->utc();
        abort_if($from->diffInDays($to) > AgendaCalendar::MAX_DAYS, 422, (string) __('Elige un rango más corto.'));
        $top = (int) ($data['top'] ?? 0);
        $days = AgendaCalendar::days($this->current->get(), $from, $to, AgendaFilters::from($data), $top);

        return response()->json([
            'days' => (object) $days['days'],
            'statuses' => $days['statuses'],
            'data' => $days['appointments'] === [] ? [] : self::many(Appointment::query()->whereIn('id', $days['appointments'])->orderBy('starts_at')->orderBy('id')->get()),
            'holds' => $days['held'] === [] ? [] : HoldPresenter::many(BookingHold::query()->whereIn('id', $days['held'])->orderBy('starts_at')->get()),
        ] + ($top > 0 ? ['counts' => AgendaCalendar::payments()] : []));
    }

    /**
     * @param  Collection<int, Appointment>  $rows
     * @return list<array<string, mixed>>
     */
    private static function many(Collection $rows): array
    {
        $contacts = Contact::query()->whereIn('id', $rows->pluck('contact_id')->unique())->get()->keyBy('id');
        $services = BookingService::query()->whereIn('id', $rows->pluck('service_id')->unique())->get()->keyBy('id');

        return array_values($rows->map(fn (Appointment $a) => self::appointment($a, $contacts->get($a->contact_id), $services->get($a->service_id)))->all());
    }

    /**
     * GET bookings/appointments/{appointment} — el detalle para el panel lateral: lo de la lista más la nota interna,
     * las respuestas a las preguntas del servicio, cuándo y por dónde se agendó y el enlace que recibió la persona.
     */
    public function showAppointment(string $appointment): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $model = Appointment::findByPublicId($appointment) ?? abort(404);
        $this->guardContact($model);
        $ws = $this->current->get();
        $service = BookingService::query()->find($model->service_id);
        $staff = $model->staff_id !== null ? BookingStaff::query()->find($model->staff_id) : null;
        $wanted = $service?->meetingProvider();

        return response()->json([
            'notes' => $model->notes,
            'answers' => array_values(array_map(fn ($a) => ['label' => (string) ($a['label'] ?? ''), 'value' => (string) ($a['value'] ?? '')], (array) ($model->answers ?? []))),
            'created_at' => $model->created_at?->toIso8601ZuluString(),
            'location_detail' => MeetingLinks::detail($model, $service),
            'manage_url' => $model->manage_token !== null ? BookingSettings::manageUrl($ws, $model->manage_token) : null,
            // La reunión de Meet o Teams (0.60.0) o, si el servicio la pide y no hay, por qué (`pending` si se está creando).
            'meeting' => $model->meeting_url !== null ? ['url' => $model->meeting_url, 'provider' => $model->meeting_provider] : null,
            'meeting_issue' => $wanted !== null && $model->meeting_url === null && $model->isActive()
                ? ($service !== null ? MeetingLinks::blocker($service, $staff) : null) ?? 'pending' : null,
            'payment' => in_array($model->payment_status, [null, 'package'], true) ? null : HoldPresenter::payment($model->payment_status,
                $model->payment_link_id !== null ? PaymentLink::query()->find($model->payment_link_id) : null, $model->price, $model->currency),
            // Lo que falta (0.82.0): el enlace vigente, cada pago y qué puede hacer quien mira. Aquí manda sobre el resumen de la lista.
            'balance' => BalancePresenter::detail($model),
            // La sesión de su paquete (0.83.0): qué número es, cuántas quedan y si volvió; null si no usa uno.
            'package' => PackagePresenter::forAppointment($model),
            // Lo que hay que devolver y de qué pagos sale, con cuánto de cada uno; null si no hay nada por devolver.
            'refund' => $model->payment_status !== 'refund_due' ? null : ['amount' => RefundPolicy::pending($model), 'currency' => $model->currency,
                'payments' => array_map(fn (array $due) => ['id' => $due['payment']->publicId(), 'amount' => $due['amount']] + HoldPresenter::payment('paid', $due['payment'], null, $model->currency)
                    + ['kind' => $due['payment']->kind], RefundPolicy::due($model))],
            // Lo que se le puede devolver (0.85.0): al cancelarla, si pagó, y al anotar «Ya la devolví», también si ya se cerró con una parte.
            'returnable' => self::returnable($model),
        ] + self::appointment($model, Contact::query()->find($model->contact_id), $service));
    }

    /**
     * La cuenta con la que se decide cuánto devolver, al cancelar o con «Ya la devolví» (0.85.0): cuánto pagó, cuánto se le devolvió, cuánto
     * queda (`left`, que vuelve como `expected`) y cuánto se le debe (`due`), con los pagos en el orden en que sale el dinero. Null si no pagó, si
     * ya no queda nada o si se atendió.
     *
     * @return array<string, mixed>|null
     */
    private static function returnable(Appointment $a): ?array
    {
        if ($a->payment_status !== 'refund_due' && (! in_array($a->payment_status, ['paid', 'refunded'], true) || ! ($a->isActive() || $a->status === 'cancelled'))) {
            return null;
        }
        $tally = RefundPolicy::tally($a);

        return (float) $tally['left'] <= 0 ? null : [...$tally, 'currency' => $a->currency,
            'payments' => array_map(fn (PaymentLink $l) => HoldPresenter::payment('paid', $l, null, $a->currency) + ['kind' => $l->balance_for !== null ? 'balance' : 'deposit'], $tally['payments'])];
    }

    /**
     * POST bookings/appointments {contact_id, service_id, start, staff_id?, notes?, other_time?, skip_rule?, waive?, waive_reason?}
     * — cita agendada desde el panel; con `other_time` (0.78.0), a cualquier hora que no choque. Un servicio que se paga antes
     * (0.79.0) aparta la hora y le manda el enlace: responde `{hold, sent_via}`. «Agendar de todas formas» (`skip_rule`) y
     * «Agendar sin cobrar» (`waive`, con el motivo) son de quien configura la agenda. Si no se puede, el 422 trae `reason`.
     */
    public function book(Request $request, ScheduleAppointment $schedule): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $data = $request->validate(['contact_id' => ['required', 'string'], 'service_id' => ['required', 'string'], 'start' => ['required', 'date'],
            'staff_id' => ['nullable', 'string'], 'notes' => ['nullable', 'string', 'max:2000'], 'other_time' => ['sometimes', 'boolean'],
            'skip_rule' => ['sometimes', 'boolean'], 'use_package' => ['sometimes', 'boolean'], 'waive' => ['sometimes', 'boolean'], 'waive_reason' => ['exclude_unless:waive,true', 'required', 'string', 'max:200']]);
        $skip = (bool) ($data['skip_rule'] ?? false);
        $waive = (bool) ($data['waive'] ?? false);
        if ($skip || $waive) {
            Gate::authorize('ws.manageServices');
        }
        $contact = ContactAccess::find((string) $data['contact_id']);
        $service = BookingService::findByPublicId((string) $data['service_id']) ?? abort(404);
        $staff = isset($data['staff_id']) ? (BookingStaff::findByPublicId((string) $data['staff_id'])->id ?? abort(404)) : null;
        try {
            $outcome = $schedule->handle($this->current->get(), $service, CarbonImmutable::parse((string) $data['start']), $contact, new BookingRequest(
                identity: 'team', channel: 'manual', staffId: $staff, notes: $data['notes'] ?? null,
                // El enlace de pago le llega al chat donde está escribiendo; si no hay, al correo.
                conversation: $service->payment_mode === 'before' && ! $waive ? BookingHoldController::openChat($contact->id) : null,
                userId: is_string($userId = $request->user()?->getAuthIdentifier()) ? $userId : null,
                teamSlots: true, otherTime: (bool) ($data['other_time'] ?? false), skipRule: $skip, waive: $waive, waiveReason: $data['waive_reason'] ?? null,
                usePackage: (bool) ($data['use_package'] ?? true)));
        } catch (SlotTaken|BookingBusy $e) {
            throw ValidationException::withMessages(['start' => $e->getMessage()]);
        } catch (PaymentLinkFailed $e) {
            throw ValidationException::withMessages(['payment' => $e->getMessage()]);
        } catch (BookingNotAllowed $e) {
            $message = self::whyNot($contact, $service, (string) $e->decision->reason);

            return response()->json(['message' => $message, 'errors' => ['service_id' => [$message]], 'reason' => $e->decision->reason], 422);
        }
        if ($outcome->hold !== null) {
            return response()->json(['hold' => HoldPresenter::one($outcome->hold), 'sent_via' => $outcome->sentVia], 201);
        }
        $a = $outcome->appointment;
        abort_if($a === null, 500);
        $this->audit->handle('appointment.created', $a, ['service' => $service->publicId()], $this->current->id());

        return response()->json(self::appointment($a, $contact, $service), 201);
    }

    /** Por qué esa persona no puede agendar ese servicio (0.79.0), en palabras para el equipo. */
    private static function whyNot(Contact $contact, BookingService $service, string $reason): string
    {
        $name = trim((string) $contact->first_name) ?: __('Esta persona');
        if ($reason === 'restricted') {
            $quote = fn (array $names): string => implode(', ', array_map(fn (mixed $n) => '«'.$n.'»', $names));
            $rule = (array) ($service->access_rule ?? []);
            $tags = $quote((array) ($rule['tags'] ?? []));
            $ids = array_map(fn (mixed $id) => PrefixedId::decode(Segment::ID_PREFIX, (string) $id) ?? '-', (array) ($rule['segments'] ?? []));
            $groups = $ids === [] ? '' : $quote(Segment::query()->whereIn('id', $ids)->orderBy('name')->pluck('name')->all());

            return match (true) {
                $tags !== '' && $groups !== '' => __(':name no tiene la etiqueta :tags ni está en el grupo :groups.', ['name' => $name, 'tags' => $tags, 'groups' => $groups]),
                $tags !== '' => __(':name no tiene la etiqueta :tags.', ['name' => $name, 'tags' => $tags]),
                $groups !== '' => __(':name no está en el grupo :groups.', ['name' => $name, 'groups' => $groups]),
                default => __(':name no cumple la regla de «:service».', ['name' => $name, 'service' => $service->name]),
            };
        }

        return match ($reason) {
            'max_reached' => __(':name ya llegó al máximo de citas de «:service».', ['name' => $name, 'service' => $service->name]),
            'package_expires' => __('El paquete de :name vence antes de esa fecha.', ['name' => $name]),
            'package_used' => __(':name ya usó todas las sesiones de su paquete.', ['name' => $name]),
            'payment_off' => __('«:service» se paga antes, pero no se puede cobrar: revisa la cuenta de cobros y el precio en Servicios.', ['service' => $service->name]),
            'plan' => __('Tu plan no incluye la agenda.'),
            default => __('«:service» está apagado. Enciéndelo en Servicios.', ['service' => $service->name]),
        };
    }

    /** POST bookings/appointments/{appointment}/{action} — confirmar, cumplida, no asistió, reprogramar, cancelar o cambiar quién atiende (`staff`, 0.78.0) */
    public function change(Request $request, string $appointment, string $action, ChangeAppointment $change): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $model = Appointment::findByPublicId($appointment) ?? abort(404);
        $this->guardContact($model);
        $ws = $this->current->get();
        try {
            match ($action) {
                'confirm' => $change->mark($ws, $model, 'confirmed'),
                'complete' => $change->mark($ws, $model, 'completed'),
                'no-show' => $change->mark($ws, $model, 'no_show'),
                'cancel' => $this->cancel($request, $ws, $model, $change),
                'reschedule' => $this->reschedule($request, $ws, $model, $change),
                'staff' => $change->assign($ws, $model, BookingStaff::findByPublicId((string) $request->validate(['staff_id' => ['required', 'string', 'max:40']])['staff_id']) ?? abort(404),
                    is_string($userId = $request->user()?->getAuthIdentifier()) ? $userId : null),
                default => abort(404),
            };
        } catch (SlotTaken|BookingBusy|InvalidArgumentException $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage()]);
        }
        $this->audit->handle('appointment.'.$action, $model, [], $ws->id);
        $model->refresh();

        return response()->json(self::appointment($model, Contact::query()->find($model->contact_id), BookingService::query()->find($model->service_id)));
    }

    /**
     * `refund` (0.79.0): lo que respondieron a «¿Le devuelves el pago?»; sin él, sí. `refund_amount` (0.85.0): solo esa parte de lo que queda, y
     * lo demás se lo queda el negocio; `expected` es lo que quedaba cuando la decidieron.
     */
    private function cancel(Request $request, Workspace $workspace, Appointment $appointment, ChangeAppointment $change): Appointment
    {
        $needed = __('Escribe cuánto le devuelves: un valor mayor que cero.');
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:120'], 'refund' => ['sometimes', 'boolean'],
            'refund_amount' => ['sometimes', 'required', 'numeric', 'gt:0', 'max:999999999', 'prohibited_if_declined:refund'], 'expected' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999'],
        ], ['refund_amount' => $needed, 'refund_amount.max' => __('Escribe un valor que no pase de lo que pagó.'), 'refund_amount.prohibited_if_declined' => __('Elige si le devuelves una parte o nada, no las dos.')]);
        $part = isset($data['refund_amount']) ? Decimal::of((string) $data['refund_amount']) : null;
        if ($part !== null && (float) $part <= 0) {
            throw ValidationException::withMessages(['refund_amount' => $needed]); // menos de un centavo
        }

        return $change->cancel($workspace, $appointment, 'staff', $data['reason'] ?? null, refund: isset($data['refund']) ? (bool) $data['refund'] : null,
            part: $part, expected: isset($data['expected']) ? Decimal::of((string) $data['expected']) : null);
    }

    private function reschedule(Request $request, Workspace $workspace, Appointment $appointment, ChangeAppointment $change): Appointment
    {
        $data = $request->validate(['start' => ['required', 'date'], 'other_time' => ['sometimes', 'boolean']]);

        return $change->reschedule($workspace, $appointment, CarbonImmutable::parse((string) $data['start']), 'staff', team: true, otherTime: (bool) ($data['other_time'] ?? false));
    }

    /** GET bookings/metrics?days=30 */
    public function metrics(Request $request): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $days = (int) ($request->validate(['days' => ['sometimes', 'integer', 'min:7', 'max:365']])['days'] ?? 30);
        $since = now()->subDays($days);
        $rows = Appointment::query()->where('starts_at', '>=', $since)->where('starts_at', '<=', now()->addDays(60))
            ->get(['status', 'service_id', 'channel', 'starts_at']);
        $past = $rows->filter(fn (Appointment $a) => $a->starts_at->isPast());
        $done = $past->whereIn('status', ['completed', 'no_show']);
        $services = BookingService::query()->pluck('name', 'id');

        return response()->json([
            'days' => $days,
            'booked' => $rows->count(),
            'upcoming' => $rows->filter(fn (Appointment $a) => $a->starts_at->isFuture() && $a->isActive())->count(),
            'completed' => $rows->where('status', 'completed')->count(),
            'no_show' => $rows->where('status', 'no_show')->count(),
            'cancelled' => $rows->where('status', 'cancelled')->count(),
            'no_show_rate' => $done->count() > 0 ? round($done->where('status', 'no_show')->count() / $done->count(), 4) : null,
            'by_service' => $rows->groupBy('service_id')->map(fn ($g, $id) => ['service' => (string) ($services[$id] ?? '—'), 'count' => $g->count(),
                'no_show' => $g->where('status', 'no_show')->count()])->values(),
            'by_channel' => $rows->groupBy('channel')->map(fn ($g, $channel) => ['channel' => (string) $channel, 'count' => $g->count()])->values(),
            'payments' => $this->paymentMetrics($since),
        ]);
    }

    /**
     * «Citas pagadas», «Cobrado por citas» y «Apartadas que no pagaron» (0.79.0). Lo devuelto y lo pagado dos veces no cuenta;
     * el dinero, solo para quien ve los tableros. Una cita que se reservó con un anticipo (0.82.0) es una cita pagada, y lo cobrado
     * incluye su saldo cuando entra. `due` es «Por cobrar»: lo que falta de las que ya se cumplieron, de cualquier fecha.
     * `packages` es «Vendido en paquetes» (0.83.0), con las mismas reglas: va aparte y nunca está dentro de `collected`; no viene si no se
     * vendió ninguno en esos días.
     *
     * @return array{paid: int, collected: string|null, due: string|null, currency: string, unpaid: int, packages?: array{count: int, sold: string|null}}
     */
    private function paymentMetrics(CarbonInterface $since): array
    {
        $currency = (string) $this->current->get()->currency;
        $paid = PaymentLink::query()->where('status', 'paid')->whereNotNull('counts_in')->where('currency', $currency)->where('paid_at', '>=', $since);
        $money = Gate::allows('ws.viewDashboards');
        $packages = (clone $paid)->whereNotNull('package_purchase_id');
        $sold = (clone $packages)->count();

        return [
            'paid' => (clone $paid)->whereNotNull('booking_id')->count(),
            'collected' => $money ? Decimal::of((string) $paid->where(fn ($q) => $q->whereNotNull('booking_id')->orWhereNotNull('balance_for'))->sum('paid_amount')) : null,
            'due' => $money ? Decimal::of((string) Appointment::query()->where('status', 'completed')->where('currency', $currency)->sum('balance_due')) : null, 'currency' => $currency,
            'unpaid' => BookingHold::query()->whereIn('status', ['expired', 'released'])->where('created_at', '>=', $since)
                ->where(fn ($q) => $q->whereNull('end_reason')->orWhereNotIn('end_reason', ['replaced', 'link_failed']))->count(),
        ] + ($sold > 0 ? ['packages' => ['count' => $sold, 'sold' => $money ? Decimal::of((string) $packages->sum('paid_amount')) : null]] : []);
    }

    /** Quien no ve todos los contactos solo ve y mueve las citas de las personas que ve (las mismas de la agenda, 0.42.0). */
    private function guardContact(Appointment $model): void
    {
        if (! Gate::allows('ws.viewAllContacts')) {
            $visible = Contact::query()->whereKey($model->contact_id);
            ContactAccess::scope($visible);
            abort_unless($visible->exists(), 404);
        }
    }

    /** La página servida por el hub (la vista previa del panel: un dominio propio no se deja enmarcar aquí). */
    private static function previewUrl(Workspace $ws): string
    {
        return rtrim((string) config('app.url'), '/').'/p/'.BookingSettings::publicKey($ws).'/reservar';
    }

    /** @return array{logo: string|null, cover: string|null} */
    private static function images(Workspace $ws): array
    {
        $settings = BookingSettings::for($ws);

        return ['logo' => BookingImages::url($ws, $settings['logo']), 'cover' => BookingImages::url($ws, $settings['cover'])];
    }

    /** QR del enlace de la página de reservas, para imprimir o compartir (data URI SVG). */
    private static function qr(string $url): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle(240, 1), new SvgImageBackEnd)))->writeString($url);

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    /** @return array<string, mixed> */
    public static function staff(BookingStaff $s): array
    {
        return [
            'id' => $s->publicId(), 'name' => $s->name, 'email' => ContactAccess::email($s->email), 'timezone' => $s->timezone, 'color' => $s->color,
            'user_id' => $s->user_id !== null ? PrefixedId::encode('usr', $s->user_id) : null, 'active' => $s->active,
            'calendar_connected' => $s->calendarConnected(),
            // Cuál calendario tiene (0.60.0), con qué cuenta y si puede crear reuniones de Teams (null: no se sabe).
            'calendar_provider' => $s->calendarProvider(),
            'calendar_email' => $s->calendarConnected() && is_string($s->calendar['email'] ?? null) ? ContactAccess::email((string) $s->calendar['email']) : null,
            'teams' => $s->calendarProvider() === 'microsoft' && is_bool($s->calendar['teams'] ?? null) ? $s->calendar['teams'] : null,
            // `reconnect`: Google o Microsoft dejaron de aceptar el acceso (0.77.0).
            'calendar_status' => $s->calendarStatus(),
            // 0.69.8: el calendario no deja leer su disponibilidad (la agenda no puede evitar sus reuniones).
            'busy_problem' => BusyTimes::problem($s),
        ];
    }

    /** @return array<string, mixed> */
    public static function appointment(Appointment $a, ?Contact $contact, ?BookingService $service): array
    {
        return [
            'id' => $a->publicId(), 'status' => $a->status, 'channel' => $a->channel,
            'starts_at' => $a->starts_at->toIso8601ZuluString(), 'ends_at' => $a->ends_at->toIso8601ZuluString(),
            // La persona la movió o la borró en su calendario y falta decidir (0.80.0); `new_link`: si se deja, el cliente recibe otro enlace.
            'calendar_change' => $a->isActive() && $a->calendar_change !== null ? $a->calendar_change + ['new_link' => $a->needsNewMeeting()] : null,
            'service' => $service !== null ? ['id' => $service->publicId(), 'name' => $service->name, 'location' => $service->location, 'color' => $service->color] : null,
            'staff_id' => $a->staff_id !== null ? PrefixedId::encode('sf', $a->staff_id) : null,
            'contact' => $contact !== null ? [
                'id' => $contact->publicId(), 'name' => trim($contact->first_name.' '.$contact->last_name) ?: null,
                'email' => ContactAccess::email($contact->email), 'phone' => ContactAccess::phone($contact->phone),
            ] : null,
            'lead_id' => $a->lead_id !== null ? PrefixedId::encode('ld', $a->lead_id) : null,
            'calendar_synced' => $a->external_calendar_event_id !== null,
            'payment_status' => $a->payment_status,
            // Se reservó con un anticipo (0.82.0): cuánto vale, cuánto pagó y cuánto falta; null si pagó todo o no paga.
            'balance' => BalancePresenter::summary($a),
            // Usa una sesión de un paquete (0.83.0), `payment_status` = `package`: de cuál compra.
            'package_purchase_id' => $a->package_purchase_id !== null ? PrefixedId::encode(PackagePurchase::ID_PREFIX, $a->package_purchase_id) : null,
        ];
    }
}
