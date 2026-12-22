<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http;

use App\Domain\Bookings\Actions\BookAppointment;
use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Bookings\Actions\HandOverAppointments;
use App\Domain\Bookings\Calendars\MeetingLinks;
use App\Domain\Bookings\Calendars\StaffCalendar;
use App\Domain\Bookings\Google\BusyTimes;
use App\Domain\Bookings\Google\GoogleCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingAvailability;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Bookings\Support\BookingImages;
use App\Domain\Bookings\Support\BookingPagePreview;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Bookings\Support\SlotFinder;
use App\Domain\Bookings\Support\SlotTaken;
use App\Domain\Connections\Providers\MicrosoftProvider;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Agenda de citas en el panel (M18). Ver la agenda y mover citas: `useLeads`;
 * configurar servicios, personas, horarios y ajustes: `manageServices`.
 */
final class BookingController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /** GET bookings — ajustes, servicios, personas, horarios y la página de reservas */
    public function overview(): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $ws = $this->current->get();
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
            'services' => BookingService::query()->orderBy('name')->get()->map(fn (BookingService $s) => self::service($s))->values(),
            // `upcoming` (0.78.0): cuántas citas tiene por atender, para preguntar quién las recibe al quitarla.
            'staff' => BookingStaff::query()->orderBy('name')->get()->map(fn (BookingStaff $s) => self::staff($s) + ['upcoming' => (int) ($upcoming[$s->id] ?? 0)])->values(),
            'availability' => BookingAvailability::query()->orderBy('weekday')->orderBy('start_time')->get()->map(fn (BookingAvailability $a) => [
                'id' => $a->publicId(), 'staff_id' => $a->staff_id !== null ? PrefixedId::encode('sf', $a->staff_id) : null,
                'weekday' => $a->weekday, 'start' => substr((string) $a->start_time, 0, 5), 'end' => substr((string) $a->end_time, 0, 5),
                'exceptions' => $a->exceptions ?? [],
            ])->values(),
        ]);
    }

    /** PUT bookings/settings */
    public function settings(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $data = $request->validate(BookingSettings::rules());
        $ws = $this->current->get();
        BookingSettings::save($ws, $data);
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

    /** POST bookings/services · PATCH bookings/services/{service} */
    public function saveService(Request $request, ?string $service = null): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $model = $service !== null ? (BookingService::findByPublicId($service) ?? abort(404)) : new BookingService;
        $data = $request->validate([
            'name' => [$model->exists ? 'sometimes' : 'required', 'string', 'max:160'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'duration_min' => ['sometimes', 'integer', 'min:5', 'max:600'], 'buffer_min' => ['sometimes', 'integer', 'min:0', 'max:'.SlotFinder::MAX_BUFFER],
            'buffer_before_min' => ['sometimes', 'integer', 'min:0', 'max:'.SlotFinder::MAX_BUFFER],
            'price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999'], 'location' => ['sometimes', Rule::in(BookingService::LOCATIONS)],
            'location_detail' => ['sometimes', 'nullable', 'string', 'max:500'],
            'meeting_provider' => ['sometimes', 'nullable', Rule::in(BookingService::MEETING_PROVIDERS)], 'color' => ['sometimes', 'nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'staff_ids' => ['sometimes', 'array'], 'staff_ids.*' => ['string'],
            'min_notice_hours' => ['sometimes', 'integer', 'min:0', 'max:720'], 'max_days_ahead' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'slot_interval_min' => ['sometimes', 'nullable', 'integer', Rule::in(BookingService::INTERVALS)],
            'max_per_day' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:200'],
            'questions' => ['sometimes', 'nullable', 'array', 'max:10'], 'questions.*.id' => ['nullable', 'string', 'max:16'],
            'questions.*.label' => ['required', 'string', 'max:160'], 'questions.*.type' => ['required', Rule::in(BookingService::QUESTION_TYPES)],
            'questions.*.required' => ['sometimes', 'boolean'], 'questions.*.options' => ['sometimes', 'array', 'max:12'],
            'questions.*.options.*' => ['nullable', 'string', 'max:80'],
            'active' => ['sometimes', 'boolean'],
        ]);
        if (array_key_exists('questions', $data)) {
            $data['questions'] = self::questions((array) ($data['questions'] ?? []));
        }
        if (array_key_exists('location_detail', $data)) {
            $data['location_detail'] = trim((string) $data['location_detail']) ?: null;
        }
        // Meet o Teams solo en un servicio en línea.
        if (($data['location'] ?? $model->location ?? 'onsite') !== 'online' && ($model->meeting_provider !== null || array_key_exists('meeting_provider', $data))) {
            $data['meeting_provider'] = null;
        }
        if (array_key_exists('staff_ids', $data)) {
            $data['staff_ids'] = array_values(array_filter(array_map(fn ($id) => BookingStaff::findByPublicId((string) $id)?->id, (array) $data['staff_ids'])));
        }
        if (! $model->exists) {
            $base = Str::slug((string) $data['name']) ?: 'servicio';
            $slug = $base;
            for ($i = 2; BookingService::query()->where('slug', $slug)->exists(); $i++) {
                $slug = $base.'-'.$i;
            }
            $data['slug'] = mb_substr($slug, 0, 80);
            $data['workspace_id'] = $this->current->id();
        }
        $model->fill($data)->save();
        $this->audit->handle($service === null ? 'booking_service.created' : 'booking_service.updated', $model, ['fields' => array_keys($data)], $this->current->id());

        return response()->json(self::service($model->refresh()), $service === null ? 201 : 200);
    }

    /** DELETE bookings/services/{service} — con citas, se desactiva */
    public function deleteService(string $service): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $model = BookingService::findByPublicId($service) ?? abort(404);
        if (Appointment::query()->where('service_id', $model->id)->exists()) {
            $model->forceFill(['active' => false])->save();
        } else {
            $model->delete();
        }
        $this->audit->handle('booking_service.deleted', $model, [], $this->current->id());

        return response()->json(null, 204);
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

    /** PUT bookings/availability {staff_id?, rows: [{weekday, start, end}], exceptions: [...]} — reemplaza el horario */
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

    /** GET bookings/appointments?from=&to=&staff=&status= */
    public function appointments(Request $request): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $data = $request->validate(['from' => ['required', 'date'], 'to' => ['required', 'date', 'after:from'], 'staff' => ['nullable', 'string'], 'status' => ['nullable', 'string']]);
        $query = Appointment::query()->where('starts_at', '>=', CarbonImmutable::parse((string) $data['from'])->utc())
            ->where('starts_at', '<', CarbonImmutable::parse((string) $data['to'])->utc())->orderBy('starts_at')->limit(1000);
        if (isset($data['staff'])) {
            $query->where('staff_id', BookingStaff::findByPublicId((string) $data['staff'])->id ?? '-');
        }
        if (isset($data['status'])) {
            $query->whereIn('status', explode(',', (string) $data['status']));
        }
        if (! Gate::allows('ws.viewAllContacts')) {
            // El rol agente ve las citas de sus contactos (los de sus conversaciones asignadas).
            $visible = Contact::query();
            ContactAccess::scope($visible);
            $query->whereIn('contact_id', $visible->select('contacts.id'));
        }
        $rows = $query->get();
        $contacts = Contact::query()->whereIn('id', $rows->pluck('contact_id')->unique())->get()->keyBy('id');
        $services = BookingService::query()->whereIn('id', $rows->pluck('service_id')->unique())->get()->keyBy('id');

        return response()->json(['data' => $rows->map(fn (Appointment $a) => self::appointment($a, $contacts->get($a->contact_id), $services->get($a->service_id)))->values()]);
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

        return response()->json(self::appointment($model, Contact::query()->find($model->contact_id), $service) + [
            'notes' => $model->notes,
            'answers' => array_values(array_map(fn ($a) => ['label' => (string) ($a['label'] ?? ''), 'value' => (string) ($a['value'] ?? '')], (array) ($model->answers ?? []))),
            'created_at' => $model->created_at?->toIso8601ZuluString(),
            'location_detail' => MeetingLinks::detail($model, $service),
            'manage_url' => $model->manage_token !== null ? BookingSettings::manageUrl($ws, $model->manage_token) : null,
            // La reunión de Meet o Teams (0.60.0) o, si el servicio la pide y no hay, por qué (`pending` si se está creando).
            'meeting' => $model->meeting_url !== null ? ['url' => $model->meeting_url, 'provider' => $model->meeting_provider] : null,
            'meeting_issue' => $wanted !== null && $model->meeting_url === null && $model->isActive()
                ? ($service !== null ? MeetingLinks::blocker($service, $staff) : null) ?? 'pending' : null,
        ]);
    }

    /** POST bookings/appointments {contact_id, service_id, start, staff_id?, notes?, other_time?} — cita agendada desde el panel; con `other_time` (0.78.0), a cualquier hora que no choque */
    public function book(Request $request, BookAppointment $book): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $data = $request->validate(['contact_id' => ['required', 'string'], 'service_id' => ['required', 'string'], 'start' => ['required', 'date'],
            'staff_id' => ['nullable', 'string'], 'notes' => ['nullable', 'string', 'max:2000'], 'other_time' => ['sometimes', 'boolean']]);
        $contact = ContactAccess::find((string) $data['contact_id']);
        $service = BookingService::findByPublicId((string) $data['service_id']) ?? abort(404);
        $staff = isset($data['staff_id']) ? (BookingStaff::findByPublicId((string) $data['staff_id'])->id ?? abort(404)) : null;
        try {
            $a = $book->handle($this->current->get(), $service, CarbonImmutable::parse((string) $data['start']), $staff, $contact->id, 'manual', $data['notes'] ?? null,
                team: true, otherTime: (bool) ($data['other_time'] ?? false));
        } catch (SlotTaken $e) {
            throw ValidationException::withMessages(['start' => $e->getMessage()]);
        }
        $this->audit->handle('appointment.created', $a, ['service' => $service->publicId()], $this->current->id());

        return response()->json(self::appointment($a, $contact, $service), 201);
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
                'cancel' => $change->cancel($ws, $model, 'staff', $request->validate(['reason' => ['nullable', 'string', 'max:120']])['reason'] ?? null),
                'reschedule' => $this->reschedule($request, $ws, $model, $change),
                'staff' => $change->assign($ws, $model, BookingStaff::findByPublicId((string) $request->validate(['staff_id' => ['required', 'string', 'max:40']])['staff_id']) ?? abort(404),
                    is_string($userId = $request->user()?->getAuthIdentifier()) ? $userId : null),
                default => abort(404),
            };
        } catch (SlotTaken|InvalidArgumentException $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage()]);
        }
        $this->audit->handle('appointment.'.$action, $model, [], $ws->id);
        $model->refresh();

        return response()->json(self::appointment($model, Contact::query()->find($model->contact_id), BookingService::query()->find($model->service_id)));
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
        ]);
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

    /**
     * Las preguntas propias de un servicio, limpias y con un ID estable (`q` + letras): el ID amarra la respuesta.
     *
     * @param  array<int, mixed>  $rows
     * @return list<array{id: string, label: string, type: string, required: bool, options: list<string>}>
     */
    public static function questions(array $rows): array
    {
        $out = [];
        $seen = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $id = is_string($row['id'] ?? null) && preg_match('/^q[a-z0-9]{3,12}$/', $row['id']) === 1 && ! isset($seen[$row['id']])
                ? $row['id'] : 'q'.Str::lower(Str::random(8));
            $seen[$id] = true;
            $type = in_array($row['type'] ?? '', BookingService::QUESTION_TYPES, true) ? (string) $row['type'] : 'text';
            $options = array_values(array_unique(array_filter(array_map(fn ($o) => trim((string) $o), (array) ($row['options'] ?? [])), fn ($o) => $o !== '')));
            if ($type === 'select' && $options === []) {
                throw ValidationException::withMessages(['questions' => __('Una pregunta de opciones necesita al menos una opción.')]);
            }
            $out[] = ['id' => $id, 'label' => trim((string) ($row['label'] ?? '')), 'type' => $type, 'required' => (bool) ($row['required'] ?? false),
                'options' => $type === 'select' ? $options : []];
        }

        return $out;
    }

    /** QR del enlace de la página de reservas, para imprimir o compartir (data URI SVG). */
    private static function qr(string $url): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle(240, 1), new SvgImageBackEnd)))->writeString($url);

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    /** @return array<string, mixed> */
    public static function service(BookingService $s): array
    {
        return [
            'id' => $s->publicId(), 'name' => $s->name, 'slug' => $s->slug, 'description' => $s->description,
            'duration_min' => $s->duration_min, 'buffer_min' => $s->buffer_min, 'price' => $s->price !== null ? (string) $s->price : null,
            'location' => $s->location, 'location_detail' => $s->location_detail, 'meeting_provider' => $s->meetingProvider(), 'color' => $s->color,
            'buffer_before_min' => $s->before(), 'slot_interval_min' => $s->slot_interval_min, 'max_per_day' => $s->max_per_day,
            'questions' => $s->questionList(),
            'staff_ids' => array_map(fn ($id) => PrefixedId::encode('sf', (string) $id), array_values((array) $s->staff_ids)),
            'min_notice_hours' => $s->min_notice_hours, 'max_days_ahead' => $s->max_days_ahead, 'active' => $s->active,
        ];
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
            'service' => $service !== null ? ['id' => $service->publicId(), 'name' => $service->name, 'location' => $service->location, 'color' => $service->color] : null,
            'staff_id' => $a->staff_id !== null ? PrefixedId::encode('sf', $a->staff_id) : null,
            'contact' => $contact !== null ? [
                'id' => $contact->publicId(), 'name' => trim($contact->first_name.' '.$contact->last_name) ?: null,
                'email' => ContactAccess::email($contact->email), 'phone' => ContactAccess::phone($contact->phone),
            ] : null,
            'lead_id' => $a->lead_id !== null ? PrefixedId::encode('ld', $a->lead_id) : null,
            'calendar_synced' => $a->external_calendar_event_id !== null,
        ];
    }
}
