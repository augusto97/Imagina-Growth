<?php

declare(strict_types=1);

namespace App\Domain\Api\Http\V1;

use App\Domain\Api\Support\ApiContext;
use App\Domain\Api\Support\ApiError;
use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Billing\Http\RequirePlanModule;
use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Bookings\Actions\ScheduleAppointment;
use App\Domain\Bookings\Data\BookingRequest;
use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Exceptions\BookingNotAllowed;
use App\Domain\Bookings\Exceptions\PaymentLinkFailed;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Bookings\Packages\PackagePresenter;
use App\Domain\Bookings\Packages\PackageReturn;
use App\Domain\Bookings\Rules\BookingRules;
use App\Domain\Bookings\Support\SlotFinder;
use App\Domain\Bookings\Support\SlotTaken;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Closure;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Citas (M18) desde otro sistema (0.80.0): se agendan por la única puerta (`ScheduleAppointment`), con los horarios que ve un
 * cliente y las reglas de cada servicio.
 */
#[Group('Citas', weight: 8)]
final class AppointmentsController
{
    use Paginates;

    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /**
     * Listar servicios de la agenda
     *
     * Los servicios activos con su duración, su precio y quién los atiende. `pay_before` dice si se paga antes de agendar.
     * Requiere `appointments:read`.
     */
    public function services(): JsonResponse
    {
        $staff = BookingStaff::query()->where('active', true)->orderBy('created_at')->get()->keyBy('id');

        return new JsonResponse(['data' => BookingService::query()->where('active', true)->orderBy('name')->get()
            ->map(fn (BookingService $s) => Presenters::service($s, $staff))->values()->all()]);
    }

    /**
     * Ver los horarios libres de un servicio
     *
     * Desde `date` (AAAA-MM-DD, en la zona horaria del negocio) y por `days` días (7 si no se dice, 14 como máximo). Son los
     * mismos que ve un cliente en la página de reservas. Requiere `appointments:read`.
     */
    public function slots(Request $request, string $service, SlotFinder $finder): JsonResponse
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'days' => ['sometimes', 'integer', 'min:1', 'max:14'], 'staff_id' => ['sometimes', 'nullable', 'string', 'max:40']]);
        $model = BookingService::findByPublicId($service);
        if ($model === null || ! $model->active) {
            return ApiError::make(404, 'not_found', __('No existe ese servicio o está apagado.'));
        }
        $staff = isset($data['staff_id']) ? BookingStaff::findByPublicId((string) $data['staff_id']) : null;
        if (isset($data['staff_id']) && $staff === null) {
            return self::invalid('staff_id', __('No existe esa persona.'));
        }
        $ws = $this->current->get();
        $slots = $finder->slots($ws, $model, CarbonImmutable::parse((string) $data['date'], $ws->timezone ?: 'America/Bogota'), (int) ($data['days'] ?? 7), $staff?->id);

        return new JsonResponse(['data' => array_map(fn (array $s) => [
            'start' => $s['start']->toIso8601ZuluString(), 'end' => $s['end']->toIso8601ZuluString(),
            'staff_id' => $s['staff_id'] !== null ? PrefixedId::encode('sf', $s['staff_id']) : null,
        ], $slots)]);
    }

    /**
     * Listar citas
     *
     * Filtros: `from` y `to` (por la hora de la cita), `status`, `contact_id` y `updated_since`. `total` es lo que vale la cita,
     * `paid` lo que ha pagado (sin lo devuelto) y `balance_due` lo que falta por cobrar si se reservó con un anticipo; los dos
     * últimos van en null si la agenda no la cobra. Una cita de un paquete de sesiones lleva `payment_status: package` y el
     * `package_purchase_id` que usó, sin dinero. Requiere `appointments:read`.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
            'status' => ['sometimes', Rule::in(Appointment::STATUSES)],
            'contact_id' => ['sometimes', 'string', 'max:40'],
            'updated_since' => ['sometimes', 'date'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = Appointment::query();
        foreach (['from' => ['starts_at', '>='], 'to' => ['starts_at', '<'], 'updated_since' => ['updated_at', '>=']] as $param => [$column, $operator]) {
            if (($at = $this->since($request, $param)) !== null) {
                $query->where($column, $operator, $at);
            }
        }
        if (is_string($status = $request->query('status'))) {
            $query->where('status', $status);
        }
        if (is_string($contact = $request->query('contact_id'))) {
            $query->where('contact_id', PrefixedId::decode('ct', $contact) ?? '-');
        }
        $pii = ApiContext::can($request, 'contacts:pii');

        return $this->paginate($query, $request, fn (Appointment $a) => Presenters::appointment($a, $pii));
    }

    /**
     * Ver una cita
     *
     * Con su pago: `total`, `paid` y `balance_due`, como en la lista. Si usó un paquete de sesiones, `package` dice qué número de
     * sesión es, cuántas le quedan y si la sesión ya volvió (`returned`). Requiere `appointments:read`.
     */
    public function show(Request $request, string $appointment): JsonResponse
    {
        $model = Appointment::findByPublicId($appointment);

        return $model === null ? self::missing() : $this->present($request, $model);
    }

    /**
     * Agendar una cita
     *
     * `start` es uno de los horarios libres del servicio. Se avisa a la persona como cuando agenda en la página, y la cita sale en
     * la agenda del equipo. Si no se puede: 409 `slot_taken` (el horario ya no está), 422 `not_allowed` (la regla del servicio no
     * lo permite para esa persona) o 409 `payment_required` (el servicio se paga antes: agéndalo desde la agenda o la página de
     * reservas). Si la persona tiene un paquete de sesiones que sirve para ese servicio, la cita usa una. Requiere
     * `appointments:write`. Acepta `Idempotency-Key`.
     */
    public function store(Request $request, ScheduleAppointment $schedule, BookingRules $rules, Entitlements $entitlements): JsonResponse
    {
        $data = $request->validate([
            'contact_id' => ['required', 'string', 'max:40'],
            'service_id' => ['required', 'string', 'max:40'],
            'start' => ['required', 'date'],
            'staff_id' => ['sometimes', 'nullable', 'string', 'max:40'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        $ws = $this->current->get();
        if (! $entitlements->allows($ws, 'bookings')) {
            return ApiError::make(402, 'plan_required', RequirePlanModule::message('bookings'));
        }
        $contact = Contact::findByPublicId((string) $data['contact_id']);
        if ($contact === null) {
            return self::invalid('contact_id', __('No existe ese contacto.'));
        }
        $service = BookingService::findByPublicId((string) $data['service_id']);
        if ($service === null || ! $service->active) {
            return self::invalid('service_id', __('No existe ese servicio o está apagado.'));
        }
        $staff = isset($data['staff_id']) ? BookingStaff::findByPublicId((string) $data['staff_id']) : null;
        if (isset($data['staff_id']) && $staff === null) {
            return self::invalid('staff_id', __('No existe esa persona.'));
        }
        $input = new BookingRequest(identity: 'team', channel: 'api', staffId: $staff?->id, notes: $data['notes'] ?? null, source: ['channel' => 'api']);
        // Un servicio que se paga antes apartaría la hora y le mandaría un cobro a la persona: por la API todavía no.
        $decision = $rules->decide($ws, $service, $contact, $input->identity, $input->place());
        if ($decision->allowed && $decision->payment === 'before') {
            return ApiError::make(409, 'payment_required', __('«:service» se paga antes de agendar y por la API todavía no se puede: agéndala desde la agenda o comparte la página de reservas.', ['service' => $service->name]));
        }

        return $this->attempt(function () use ($schedule, $ws, $service, $contact, $data, $input, $request): JsonResponse {
            $outcome = $schedule->handle($ws, $service, CarbonImmutable::parse((string) $data['start']), $contact, $input);
            if ($outcome->appointment === null) {
                return ApiError::make(409, 'payment_required', __('La hora quedó apartada, pero falta el pago: la cita se agenda sola cuando la persona pague.'));
            }
            $this->audit->handle('appointment.created', $outcome->appointment, ['service' => $service->publicId(), 'via' => 'api'], $ws->id);

            return $this->present($request, $outcome->appointment, 201);
        }, $service);
    }

    /**
     * Mover una cita
     *
     * A otro horario libre (`start`), con la misma persona que atiende. Se le avisa al cliente. Requiere `appointments:write`.
     * Acepta `Idempotency-Key`.
     */
    public function reschedule(Request $request, string $appointment, ChangeAppointment $change): JsonResponse
    {
        $data = $request->validate(['start' => ['required', 'date']]);
        $model = Appointment::findByPublicId($appointment);
        if ($model === null) {
            return self::missing();
        }

        return $this->attempt(function () use ($change, $model, $data, $request): JsonResponse {
            $change->reschedule($this->current->get(), $model, CarbonImmutable::parse((string) $data['start']), 'staff');
            $this->audit->handle('appointment.reschedule', $model, ['via' => 'api'], $model->workspace_id);

            return $this->present($request, $model->refresh());
        });
    }

    /**
     * Cancelar una cita
     *
     * Con `reason` opcional. Se le avisa al cliente. Una cita que ya se pagó se cancela en la agenda, donde se decide la
     * devolución: aquí responde 409 `paid_appointment`. Requiere `appointments:write`. Acepta `Idempotency-Key`.
     */
    public function cancel(Request $request, string $appointment, ChangeAppointment $change): JsonResponse
    {
        $data = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:120']]);
        $model = Appointment::findByPublicId($appointment);
        if ($model === null) {
            return self::missing();
        }
        if ($model->payment_status === 'paid' && $model->isActive()) {
            return ApiError::make(409, 'paid_appointment', __('Esta cita ya se pagó: cancélala en la agenda para decidir si se devuelve el dinero.'));
        }
        $active = $model->isActive();

        return $this->attempt(function () use ($change, $model, $data, $request, $active): JsonResponse {
            $change->cancel($this->current->get(), $model, 'staff', $data['reason'] ?? null);
            if ($active) {
                $this->audit->handle('appointment.cancel', $model, ['via' => 'api'], $model->workspace_id);
            }

            return $this->present($request, $model->refresh());
        });
    }

    /** @param  Closure(): JsonResponse  $do */
    private function attempt(Closure $do, ?BookingService $service = null): JsonResponse
    {
        try {
            return $do();
        } catch (SlotTaken $e) {
            return ApiError::make(409, 'slot_taken', $e->getMessage(), ['start' => [$e->getMessage()]]);
        } catch (BookingBusy|LockTimeoutException) {
            return ApiError::make(503, 'unavailable', __('Otra persona está agendando en este momento. Intenta de nuevo.'), headers: ['Retry-After' => '3']);
        } catch (PaymentLinkFailed $e) {
            return ApiError::make(409, 'payment_required', $e->getMessage());
        } catch (BookingNotAllowed $e) {
            return ApiError::make(422, 'not_allowed', self::whyNot($e->decision->reason, $service->name ?? ''), ['service_id' => [(string) ($e->decision->reason ?? 'not_allowed')]]);
        } catch (InvalidArgumentException $e) {
            return ApiError::make(409, 'conflict', $e->getMessage());
        }
    }

    /** Por qué esa persona no puede agendar ese servicio, sin decir la etiqueta ni el grupo de la regla. */
    private static function whyNot(?string $reason, string $service): string
    {
        return match ($reason) {
            'plan' => RequirePlanModule::message('bookings'),
            'inactive' => __('«:service» está apagado.', ['service' => $service]),
            'max_reached' => __('Esta persona ya llegó al máximo de citas de «:service».', ['service' => $service]),
            'package_expires' => __('El paquete de esta persona vence antes de esa fecha.'),
            'package_used' => __('Esta persona ya usó todas las sesiones de su paquete.'),
            'payment_off' => __('«:service» se paga antes, pero no se puede cobrar: revisa la cuenta de cobros y el precio en Servicios.', ['service' => $service]),
            'restricted' => __('Esta persona no cumple la regla de quién puede agendar «:service».', ['service' => $service]),
            default => __('«:service» no se puede agendar para esta persona.', ['service' => $service]),
        };
    }

    private function present(Request $request, Appointment $a, int $status = 200): JsonResponse
    {
        return new JsonResponse(['data' => Presenters::appointment($a, ApiContext::can($request, 'contacts:pii')) + ['package' => self::package($a)]], $status);
    }

    /** @return array{purchase_id: string, name: string, session: int|null, sessions_total: int, sessions_left: int, expires_at: string|null, returned: bool}|null */
    private static function package(Appointment $a): ?array
    {
        $p = PackagePresenter::forAppointment($a);

        return $p === null ? null : ['purchase_id' => $p['purchase_id'], 'name' => $p['name'], 'session' => $p['session'], 'sessions_total' => $p['total'], 'sessions_left' => $p['available'],
            'expires_at' => Presenters::date(PackageReturn::purchase($a)?->expires_at), 'returned' => $p['returned']];
    }

    private static function missing(): JsonResponse
    {
        return ApiError::make(404, 'not_found', __('No existe esa cita.'));
    }

    private static function invalid(string $field, string $message): JsonResponse
    {
        return ApiError::make(422, 'validation_failed', ApiError::defaultMessage(422), [$field => [$message]]);
    }
}
