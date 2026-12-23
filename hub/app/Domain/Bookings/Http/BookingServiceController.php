<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingAccessLink;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Bookings\Packages\PackageTexts;
use App\Domain\Bookings\Rules\BookingDecision;
use App\Domain\Bookings\Rules\BookingRules;
use App\Domain\Bookings\Rules\DepositAmount;
use App\Domain\Bookings\Support\SlotFinder;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Support\Gateways;
use App\Domain\Payments\Support\PaymentTexts;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Los servicios de la agenda en el panel (M18): crear, editar y quitar (`manageServices`) y, desde la 0.79.0, para quién es
 * cada uno, si se paga antes y qué puede agendar una persona. Separado de `BookingController` en la 0.79.0.
 */
final class BookingServiceController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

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
            // Para quién es y si se paga (0.79.0).
            'access' => ['sometimes', Rule::in(BookingService::ACCESS)],
            ...self::ruleRules('access_rule'), ...self::ruleRules('free_rule'),
            'on_page' => ['sometimes', 'boolean'], 'on_chat' => ['sometimes', 'boolean'],
            'offer_when' => ['sometimes', 'nullable', 'string', 'max:300'],
            'max_per_contact' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:50'],
            'max_per_contact_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
            'payment_mode' => ['sometimes', Rule::in(BookingService::PAYMENT_MODES)],
            'hold_minutes' => ['sometimes', 'integer', Rule::in(BookingService::HOLD_OPTIONS)],
            'payment_account_id' => ['sometimes', 'nullable', 'string', 'max:40'],
            'refund_hours' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:720'],
            // Cuánto se paga para reservar (0.82.0). El tipo y su valor van juntos.
            'deposit_type' => ['sometimes', Rule::in(BookingService::DEPOSIT_TYPES)],
            'deposit_value' => ['required_if:deposit_type,percent', 'required_if:deposit_type,fixed', 'nullable', 'numeric', 'min:0', 'max:999999999'],
        ], ['deposit_value.required_if' => __('Escribe cuánto paga para reservar.')]);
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
        $data = $this->rules($model, $data);
        if (! $model->exists) {
            $base = Str::slug((string) $data['name']) ?: 'servicio';
            $base = in_array($base, BookingService::RESERVED_SLUGS, true) ? $base.'-servicio' : $base;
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

    /**
     * GET bookings/services/for/{contact} — lo que puede agendar esa persona y por qué (0.79.0): «Probar con una persona».
     * Con sus enlaces personales vigentes, para poder anularlos.
     */
    public function forContact(string $contact): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $person = ContactAccess::find($contact);
        $rules = app(BookingRules::class);

        return response()->json([
            'data' => array_map(fn (array $row) => self::forPerson($row['service'], $row['decision']) + [
                'last_at' => $row['decision']->reason === 'max_reached' ? $rules->lastUse($row['service'], $person)?->toIso8601ZuluString() : null,
            ], $rules->offered($this->current->get(), $person, 'team', 'panel')),
            'links' => BookingAccessLink::query()->where('contact_id', $person->id)->whereNull('revoked_at')->where('expires_at', '>', now())->orderByDesc('id')->limit(20)->get()
                ->map(fn (BookingAccessLink $l) => ['id' => $l->publicId(), 'created_via' => $l->created_via, 'created_at' => $l->created_at?->toIso8601ZuluString(),
                    'expires_at' => $l->expires_at->toIso8601ZuluString(), 'last_used_at' => $l->last_used_at?->toIso8601ZuluString()])->all(),
        ]);
    }

    /**
     * Un servicio con su decisión para una persona (`ServiceForContact` en `features/agenda/types.ts`).
     *
     * @return array{service: array{id: string, name: string, duration_min: int, location: string, color: string|null}, decision: array<string, mixed>}
     */
    public static function forPerson(BookingService $s, BookingDecision $d): array
    {
        return [
            'service' => ['id' => $s->publicId(), 'name' => $s->name, 'duration_min' => $s->duration_min, 'location' => $s->location, 'color' => $s->color],
            // `total` y `balance` (0.82.0): lo que vale y lo que queda después de reservar; sin anticipo, `balance` es «0.00».
            'decision' => ['allowed' => $d->allowed, 'reason' => $d->reason, 'payment' => $d->payment, 'amount' => $d->amount, 'currency' => $d->currency,
                'total' => $d->total, 'balance' => $d->balance(),
                'hold_minutes' => $d->holdMinutes, 'because' => $d->because,
                // Usa una sesión de su paquete (0.83.0): cuál, cuántas le quedan y hasta cuándo puede agendar; null si no.
                'package' => ($package = $d->package()) === null ? null : ['id' => $package->publicId(), 'name' => $package->name, 'left_text' => PackageTexts::left($package),
                    'available' => $package->remaining, 'bookable_until' => $d->bookableUntil()?->toIso8601ZuluString()],
                // Lo que pagaría sin usarlo: «No usar el paquete».
                'without_package' => $d->otherwise === null ? null : ['payment' => $d->otherwise->payment, 'amount' => $d->otherwise->amount, 'currency' => $d->otherwise->currency]],
        ];
    }

    /** @return array<string, list<mixed>> una regla: hasta 10 etiquetas y 10 grupos */
    private static function ruleRules(string $field): array
    {
        return [$field => ['sometimes', 'nullable', 'array'], $field.'.tags' => ['sometimes', 'array', 'max:10'], $field.'.tags.*' => ['nullable', 'string', 'max:64'],
            $field.'.segments' => ['sometimes', 'array', 'max:10'], $field.'.segments.*' => ['string', 'max:40']];
    }

    /**
     * Las reglas del servicio, limpias (0.79.0). No deja activar el pago si falta algo para cobrar ni restringirlo sin decir a
     * quién; guardar otra cosa de un servicio que ya estaba así no se bloquea (la tarjeta avisa qué arreglar).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function rules(BookingService $model, array $data): array
    {
        foreach (['access_rule', 'free_rule'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = self::rule($data[$field]);
            }
        }
        if (array_key_exists('offer_when', $data)) {
            $data['offer_when'] = trim((string) $data['offer_when']) ?: null;
        }
        if (array_key_exists('payment_account_id', $data)) {
            $data['payment_account_id'] = $data['payment_account_id'] === null ? null
                : (PaymentAccount::findByPublicId($data['payment_account_id'])->id ?? throw ValidationException::withMessages(['payment_account_id' => __('Esa cuenta de cobros ya no existe. Elige otra.')]));
        }
        if (array_key_exists('deposit_type', $data) || array_key_exists('deposit_value', $data)) {
            $data['deposit_type'] ??= $model->deposit_type;
            $data['deposit_value'] = $data['deposit_type'] === 'full' ? null : ($data['deposit_value'] ?? $model->deposit_value);
        }
        $after = (clone $model)->fill(array_intersect_key($data, array_flip(['access', 'access_rule', 'price', 'payment_mode', 'payment_account_id', 'deposit_type', 'deposit_value'])));
        if ($after->access === 'restricted' && $after->isDirty(['access', 'access_rule']) && BookingRules::emptyRule($after->access_rule)) {
            throw ValidationException::withMessages(['access_rule' => __('Elige al menos una etiqueta o un grupo.')]);
        }
        if ($after->payment_mode === 'before' && $after->isDirty(['payment_mode', 'payment_account_id', 'price'])) {
            $workspace = $this->current->get();
            $rules = app(BookingRules::class);
            $problem = $rules->paymentProblem($workspace, $after);
            if ($problem === 'price') {
                throw ValidationException::withMessages(['price' => __('Pon un precio mayor que cero para cobrar esta cita.')]);
            }
            // Cambiar solo el precio de un servicio con la cuenta desconectada se guarda: la tarjeta ya lo avisa.
            if ($problem !== null && $after->isDirty(['payment_mode', 'payment_account_id'])) {
                $account = $rules->account($after);
                throw ValidationException::withMessages($account === null
                    ? ['payment_mode' => Gateways::forCurrency((string) ($workspace->currency ?: 'COP')) === []
                        ? PaymentTexts::connectFirst((string) $workspace->currency) : __('Conecta Mercado Pago o Wompi en Conexiones → Cobros para cobrar tus citas.')]
                    : ['payment_account_id' => __('Tu cuenta de :provider cobra en :theirs y tus precios están en :yours. Usa una cuenta en la misma moneda.',
                        ['provider' => PaymentTexts::provider($account->provider), 'theirs' => $account->currency, 'yours' => $workspace->currency])]);
            }
        }

        self::checkDeposit($after, $this->current->get());

        return $data;
    }

    /**
     * El anticipo que se acaba de poner (0.82.0): un porcentaje entero de 10 a 90 o un valor menor que el precio. Bajar el precio
     * por debajo de un valor fijo que ya estaba no se bloquea: ese servicio cobra todo y su tarjeta lo avisa.
     */
    private static function checkDeposit(BookingService $after, Workspace $workspace): void
    {
        $value = (float) $after->deposit_value;
        if ($after->deposit_type === 'percent' && $after->isDirty(['deposit_type', 'deposit_value'])) {
            [$min, $max] = BookingService::DEPOSIT_PERCENT;
            if ($value < $min || $value > $max || floor($value) !== $value) {
                throw ValidationException::withMessages(['deposit_value' => __('Escribe un porcentaje entero, de :min a :max.', ['min' => $min, 'max' => $max])]);
            }
        }
        if ($after->deposit_type !== 'fixed' || ! $after->isDirty(['deposit_type', 'deposit_value', 'payment_mode'])) {
            return;
        }
        if ($value <= 0) {
            throw ValidationException::withMessages(['deposit_value' => __('Escribe un valor mayor que cero.')]);
        }
        if ($after->payment_mode === 'before' && (float) DepositAmount::for($after, $workspace) >= (float) $after->price) {
            throw ValidationException::withMessages(['deposit_value' => __('El anticipo tiene que ser menor que el precio. Si quieres cobrar todo, elige «Todo».')]);
        }
    }

    /**
     * Una regla limpia: etiquetas sin repetir (no cambian por mayúsculas ni tildes) y solo grupos que existen.
     *
     * @return array{tags: list<string>, segments: list<string>}|null
     */
    private static function rule(mixed $input): ?array
    {
        $input = is_array($input) ? $input : [];
        $tags = [];
        foreach ((array) ($input['tags'] ?? []) as $tag) {
            $tag = Str::squish((string) $tag);
            if ($tag !== '') {
                $tags[Str::lower(Str::ascii($tag))] ??= $tag;
            }
        }
        $ids = array_filter(array_map(fn ($id) => PrefixedId::decode(Segment::ID_PREFIX, (string) $id), (array) ($input['segments'] ?? [])));
        $segments = $ids === [] ? [] : Segment::query()->whereKey(array_values($ids))->orderBy('name')->get()->map(fn (Segment $s) => $s->publicId())->all();

        return $tags === [] && $segments === [] ? null : ['tags' => array_values($tags), 'segments' => array_values($segments)];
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

    /** @return array<string, mixed> */
    public static function service(BookingService $s): array
    {
        $workspace = app(CurrentWorkspace::class)->get();

        return [
            'id' => $s->publicId(), 'name' => $s->name, 'slug' => $s->slug, 'description' => $s->description,
            'duration_min' => $s->duration_min, 'buffer_min' => $s->buffer_min, 'price' => $s->price !== null ? (string) $s->price : null,
            'location' => $s->location, 'location_detail' => $s->location_detail, 'meeting_provider' => $s->meetingProvider(), 'color' => $s->color,
            'buffer_before_min' => $s->before(), 'slot_interval_min' => $s->slot_interval_min, 'max_per_day' => $s->max_per_day,
            'questions' => $s->questionList(),
            'staff_ids' => array_map(fn ($id) => PrefixedId::encode('sf', (string) $id), array_values((array) $s->staff_ids)),
            'min_notice_hours' => $s->min_notice_hours, 'max_days_ahead' => $s->max_days_ahead, 'active' => $s->active,
            // Reglas (0.79.0). `issue` dice si hay algo que arreglar para que se pueda agendar.
            'access' => $s->access, 'access_rule' => self::shownRule($s->access_rule), 'on_page' => $s->on_page, 'on_chat' => $s->on_chat, 'offer_when' => $s->offer_when,
            'max_per_contact' => $s->max_per_contact, 'max_per_contact_days' => $s->max_per_contact_days,
            'payment_mode' => $s->payment_mode, 'hold_minutes' => $s->hold_minutes, 'free_rule' => self::shownRule($s->free_rule),
            'payment_account_id' => $s->payment_account_id !== null ? PrefixedId::encode(PaymentAccount::ID_PREFIX, $s->payment_account_id) : null,
            'refund_hours' => $s->refund_hours, 'issue' => app(BookingRules::class)->issue($workspace, $s),
            // Cuánto se paga para reservar (0.82.0). `above_price`: el valor fijo ya no es menor que el precio y se cobra todo.
            'deposit' => DepositAmount::present($s, $workspace),
        ];
    }

    /**
     * @param  array{tags?: list<string>, segments?: list<string>}|null  $rule
     * @return array{tags: list<string>, segments: list<string>}|null
     */
    private static function shownRule(?array $rule): ?array
    {
        return $rule === null ? null : ['tags' => array_values($rule['tags'] ?? []), 'segments' => array_values($rule['segments'] ?? [])];
    }
}
