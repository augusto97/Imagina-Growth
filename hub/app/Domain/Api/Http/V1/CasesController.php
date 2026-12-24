<?php

declare(strict_types=1);

namespace App\Domain\Api\Http\V1;

use App\Domain\Api\Actions\ResolveApiContact;
use App\Domain\Api\Support\ApiContext;
use App\Domain\Api\Support\ApiError;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Cases\Actions\OpenCaseFromApi;
use App\Domain\Cases\Actions\OpenCaseFromForm;
use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Exceptions\CaseApiFull;
use App\Domain\Cases\Exceptions\CaseRefused;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Models\SupportCaseEvent;
use App\Domain\Cases\Support\CaseInput;
use App\Domain\Cases\Support\CaseLink;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Los casos (0.94.0, docs/diseno/casos-pqr-ayuda.md): lo que una persona pidió o reclamó y hay que averiguar, con su número y su fecha límite.
 * Otro sistema los lee y los abre; se atienden en la app.
 */
#[Group('Casos', weight: 10)]
final class CasesController
{
    use Paginates;

    public function __construct(private readonly CurrentWorkspace $current) {}

    /**
     * Listar casos
     *
     * Filtros: `status` (`received`, `reviewing`, `waiting`, `resolved`, `cancelled` u `open`, los tres primeros), `kind` (`request`, `complaint`,
     * `claim`, `return`, `warranty` o `suggestion`), `contact_id`, `number` y `updated_since`. Trae lo que el cliente también puede ver: las notas de tu
     * equipo no salen. Sin `contacts:pii`, los correos y teléfonos que haya en los textos van tapados y `url` viene en null. Requiere `cases:read`.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['sometimes', Rule::in(['open', ...SupportCase::STATUSES])],
            'kind' => ['sometimes', Rule::in(SupportCase::KINDS)],
            'contact_id' => ['sometimes', 'string', 'max:40'],
            'number' => ['sometimes', 'integer', 'min:1'],
            'updated_since' => ['sometimes', 'date'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = SupportCase::query();
        if (is_string($status = $request->query('status'))) {
            $query->whereIn('status', $status === 'open' ? SupportCase::OPEN : [$status]);
        }
        foreach (['kind', 'number'] as $field) {
            if (is_string($value = $request->query($field))) {
                $query->where($field, $value);
            }
        }
        if (is_string($contact = $request->query('contact_id'))) {
            $query->where('contact_id', PrefixedId::decode('ct', $contact) ?? '-');
        }
        if (($since = $this->since($request, 'updated_since')) !== null) {
            $query->where('updated_at', '>=', $since);
        }
        [$pii, $page] = $this->sees($request);

        return $this->paginate($query, $request, fn (SupportCase $c) => Presenters::supportCase($c, $pii, $page));
    }

    /**
     * Ver un caso
     *
     * Con `history`: lo que ha pasado, en orden, igual que lo ve el cliente en la página de su caso (`by` dice quién: `team`, `customer`, `agent`, el
     * agente con IA, o `app`). Requiere `cases:read`.
     */
    public function show(Request $request, string $case): JsonResponse
    {
        $model = SupportCase::findByPublicId($case);
        if ($model === null) {
            return ApiError::make(404, 'not_found', __('No existe ese caso.'));
        }
        [$pii, $page] = $this->sees($request);
        $history = $model->events()->where('visible', true)->get()->map(fn (SupportCaseEvent $e): array => Presenters::caseEvent($e, $pii))->values()->all();

        return new JsonResponse(['data' => Presenters::supportCase($model, $pii, $page) + ['history' => $history]]);
    }

    /**
     * Abrir un caso
     *
     * De un contacto (`contact_id`, o `email`/`phone`, y se crea o se une) o de quien escribe en un chat (`conversation_id`). `kind` dice de qué es y
     * `what`, qué pasó, como lo va a leer tu equipo. `order_id`, `appointment_id` o `reference` (el número del pedido o de la factura que te dio) dicen de
     * qué habla: tienen que ser de esa persona. `received_at` es cuándo lo dijo, si fue antes de ahora: de ahí se cuenta el plazo.
     *
     * A la persona no se le escribe nada, salvo con `notify: true`: entonces recibe el número y el enlace de su caso por donde se pueda, y
     * `notified_by` dice por dónde (null si no hubo cómo).
     *
     * Responde 201 con `created: true`, o 200 con `created: false` y el caso que ya estaba si repites la `Idempotency-Key` (también después de 24
     * horas) o si esa persona ya tiene abierto hoy otro del mismo tipo con las mismas palabras. Hay un tope de casos al día por persona y por negocio:
     * al pasarlo responde 429 `too_many_cases`. Si tu sistema también abre casos cuando recibe el aviso `case.opened`, que ignore los que traen
     * `via: "api"`: los abrió él. Requiere `cases:write`. Acepta `Idempotency-Key`.
     */
    public function store(Request $request, OpenCaseFromApi $open, ResolveApiContact $resolver): JsonResponse
    {
        $data = $request->validate([
            'contact_id' => ['nullable', 'string', 'max:40', 'required_without_all:email,phone,conversation_id'],
            'email' => ['nullable', 'email:rfc', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'first_name' => ['nullable', 'string', 'max:80'],
            'last_name' => ['nullable', 'string', 'max:80'],
            'country' => ['nullable', 'string', 'size:2'],
            'site_id' => ['nullable', 'string', 'max:40'],
            'conversation_id' => ['nullable', 'string', 'max:40'],
            'kind' => ['required', Rule::in(SupportCase::KINDS)],
            'what' => ['required', 'string', 'max:'.CaseDesk::MAX_TEXT],
            'subject' => ['nullable', 'string', 'max:'.CaseDesk::MAX_SUBJECT],
            'order_id' => ['nullable', 'string', 'max:40'],
            'appointment_id' => ['nullable', 'string', 'max:40'],
            'reference' => ['nullable', 'string', 'max:60'],
            'received_at' => ['nullable', 'date'],
            'notify' => ['sometimes', 'boolean'],
        ]);
        $ws = $this->current->get();
        $chat = null;
        if (isset($data['conversation_id'])) {
            $chat = ContactRelationship::onlyBusiness(Conversation::query())->find(PrefixedId::decode(Conversation::ID_PREFIX, (string) $data['conversation_id']) ?? '-');
            if ($chat === null) {
                return self::invalid('conversation_id', __('No existe esa conversación.'));
            }
        }
        if (isset($data['contact_id']) || $chat !== null) {
            $contact = isset($data['contact_id']) ? Contact::findByPublicId((string) $data['contact_id']) : Contact::query()->find($chat?->contact_id);
            if ($contact === null || $contact->getAttribute('merged_into_id') !== null) {
                return self::invalid('contact_id', __('No existe ese contacto.'));
            }
        } else {
            $site = ResolveApiContact::site($data['site_id'] ?? null);
            if (ResolveApiContact::missing($data['site_id'] ?? null, $site)) {
                return ApiError::make(422, 'no_site', __('No existe ese sitio. Envía un site_id válido, o no lo mandes.'), ['site_id' => [__('Sitio no encontrado.')]]);
            }
            try {
                [$contact] = $resolver->handle($ws, $site, $data);
            } catch (InvalidArgumentException $e) {
                return self::invalid('email', $e->getMessage());
            }
        }

        $own = ExportContactData::contactIds($contact);
        $order = isset($data['order_id']) ? Order::query()->whereIn('contact_id', $own)->find(PrefixedId::decode(Order::ID_PREFIX, (string) $data['order_id']) ?? '-') : null;
        if (isset($data['order_id']) && $order === null) {
            return self::invalid('order_id', __('No existe ese pedido o es de otra persona.'));
        }
        $visit = isset($data['appointment_id']) ? Appointment::query()->whereIn('contact_id', $own)->find(PrefixedId::decode(Appointment::ID_PREFIX, (string) $data['appointment_id']) ?? '-') : null;
        if (isset($data['appointment_id']) && $visit === null) {
            return self::invalid('appointment_id', __('No existe esa cita o es de otra persona.'));
        }
        // El número que dio la persona: si es de un pedido suyo queda unido a él; si no, escrito, y el equipo lo ve.
        $reference = $data['reference'] ?? null;
        $found = $reference !== null && $order === null ? OpenCaseFromForm::order($contact, ltrim($reference, '# ')) : null;

        try {
            $case = $open->handle($ws, new CaseInput(
                kind: $data['kind'], what: $data['what'], contact: $contact, subject: $data['subject'] ?? null, chat: $chat, orderId: $order->id ?? $found, appointmentId: $visit?->id,
                reference: $found === null ? $reference : null, receivedAt: isset($data['received_at']) ? CarbonImmutable::parse((string) $data['received_at'], $ws->timezone)->utc() : null,
                tell: (bool) ($data['notify'] ?? false),
            ), self::clientId($request));
        } catch (CaseRefused $e) {
            return self::invalid(['kind' => 'kind', 'received' => 'received_at', 'chat' => 'conversation_id'][$e->reason] ?? 'what', $e->getMessage());
        } catch (CaseApiFull $e) {
            return ApiError::make(429, 'too_many_cases', __('Hoy ya se abrieron por la API todos los casos que se pueden, de esta persona o de tu negocio. Si tu sistema abre casos al recibir el aviso case.opened, que ignore los que traen via «api».'),
                headers: ['Retry-After' => (string) $e->seconds]);
        }
        $sent = $case->events()->where('kind', 'opened')->value('sent_by');
        [$pii, $page] = $this->sees($request);

        return new JsonResponse([
            'data' => Presenters::supportCase($case, $pii, $page),
            'created' => $case->wasRecentlyCreated,
            'notified_by' => in_array($sent, ['chat', 'whatsapp', 'template', 'email'], true) ? $sent : null,
        ], $case->wasRecentlyCreated ? 201 : 200);
    }

    /** @return array{0: bool, 1: string|null} si el token ve datos personales y lo que va antes de la clave en el enlace de cada caso */
    private function sees(Request $request): array
    {
        $pii = ApiContext::can($request, 'contacts:pii');

        return [$pii, $pii ? CaseLink::base($this->current->get()) : null];
    }

    /** La misma `Idempotency-Key` del mismo token es el mismo caso para siempre, no solo mientras se guarda la respuesta. */
    private static function clientId(Request $request): ?string
    {
        $key = trim((string) $request->header('Idempotency-Key'));

        return $key !== '' ? 'api-'.sha1(ApiContext::client($request)->id.'|'.$key) : null;
    }

    private static function invalid(string $field, string $message): JsonResponse
    {
        return ApiError::make(422, 'validation_failed', ApiError::defaultMessage(422), [$field => [$message]]);
    }
}
