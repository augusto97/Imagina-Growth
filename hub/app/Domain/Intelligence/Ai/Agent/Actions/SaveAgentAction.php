<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Intelligence\Ai\Agent\Gallery\ActionGallery;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Runners\ActionRunners;
use App\Domain\Intelligence\Ai\Agent\Support\ActionHealth;
use App\Domain\Intelligence\Ai\Agent\Support\ActionTemplate;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Net\SafeUrl;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Crea, cambia y borra las acciones propias del agente (0.22.0, docs/diseno/acciones-revisor.md §3.1). Valida todo:
 * la URL con `SafeUrl::problem()` (HTTPS pública; las `{{campo}}` solo en la ruta y la consulta, nunca en el host), los
 * encabezados (ninguno de autenticación suelto: el secreto va en `auth_secret`, cifrado), el cuerpo (JSON con los valores
 * de ejemplo) y que cada `{{…}}` nombre algo que existe. Cambiar la llamada recalcula `version_hash` y una acción activa
 * vuelve a borrador hasta probarla otra vez. Auditoría `agent.action_saved` / `agent.action_deleted` sin el secreto.
 *
 * `handle` es la de una llamada propia. Las de otro tipo (una hoja, la herramienta de otra app) revisan lo suyo y guardan con `store`. Una hecha
 * desde la lista (0.90.0, `Gallery\AppDraft`) es una llamada: pasa por la misma revisión (`read`) y se puede cambiar toda aquí.
 */
final class SaveAgentAction
{
    /** Nombres de encabezados que nunca se escriben a mano (los pone el hub o son de autenticación). */
    private const RESERVED_HEADERS = ['authorization', 'cookie', 'set-cookie', 'host', 'content-length', 'content-type', 'accept', 'user-agent',
        'idempotency-key', 'x-igr-action', 'proxy-authorization', 'transfer-encoding', 'connection'];

    /** Palabras que delatan un secreto en el nombre de un encabezado. */
    private const SECRET_WORDS = ['key', 'token', 'secret', 'auth', 'password', 'pass'];

    private const HEADER_NAME = '/^[A-Za-z0-9][A-Za-z0-9-]{0,63}$/';

    private const FIELD_KEY = '/^[a-z0-9_]{1,32}$/';

    private const RESERVED_FIELD_KEYS = ['contacto', 'conversacion', 'respuesta'];

    public function __construct(private readonly RecordAuditLog $audit, private readonly Entitlements $entitlements) {}

    public function max(Workspace $workspace): int
    {
        return $this->entitlements->limit($workspace, 'agent_actions') ?? (int) config('igr-ai.actions.max_per_workspace', 20);
    }

    /** Las que cuentan para el tope. Una herramienta de otra app que está apagada no: solo guarda lo que se escribió de ella (0.90.0). */
    public function used(Workspace $workspace): int
    {
        return AgentAction::query()->where('workspace_id', $workspace->id)->where(fn ($q) => $q->where('type', '!=', 'mcp')->orWhere('status', '!=', 'paused'))->count();
    }

    /**
     * @param  array<string, mixed>  $input  lo que manda el estudio
     */
    public function handle(Workspace $workspace, ?AgentAction $action, array $input, ?string $userId): AgentAction
    {
        if ($action !== null && $action->type !== 'http') {
            throw ValidationException::withMessages(['type' => __('Esta acción no es una llamada: se cambia desde su propia pantalla.')]);
        }
        [$data, $hash] = $this->read($input, $action);

        return $this->store($workspace, $action, 'http', $data, $hash, $userId);
    }

    /**
     * Lo que manda el estudio, revisado y con su huella, sin guardarlo (0.90.0): lo mismo se prueba y se guarda.
     *
     * @param  array<string, mixed>  $input
     * @param  array{template: string, template_setup: array<string, mixed>, hidden_url: string|null}|null  $app  lo de una acción de la lista (`AppDraft`); null, viene del editor de siempre
     * @return array{0: array<string, mixed>, 1: string}
     *
     * @throws ValidationException
     */
    public function read(array $input, ?AgentAction $action, ?array $app = null): array
    {
        // Sin un texto propio, el resumen que confirma el cliente se arma con sus datos (`AskedSummary`).
        $data = $this->validate($input, $app !== null || ($action !== null && ActionGallery::of($action)?->confirm !== null));
        $secret = $action?->auth_secret;
        $moved = null;
        if (array_key_exists('auth_secret', $input)) {
            $secret = is_string($input['auth_secret']) && trim($input['auth_secret']) !== '' ? trim($input['auth_secret']) : null;
        } elseif ($secret !== null && $action !== null) {
            $moved = self::newPlace($action, $data['request']);
        }
        if ($data['auth_type'] === 'none') {
            $secret = null;
        } elseif ($moved !== null) {
            throw ValidationException::withMessages(['auth_secret' => __('La clave guardada es de otro sitio. Escribe la de :host.', ['host' => $moved])]);
        } elseif ($secret === null) {
            throw ValidationException::withMessages(['auth_secret' => __('Escribe la clave o el token para conectarte a tu sistema.')]);
        } elseif ($data['auth_type'] === 'basic' && (! str_contains($secret, ':') || str_starts_with($secret, ':'))) {
            // Con `basic`, el secreto es `usuario:contraseña` (el usuario no lleva «:»).
            throw ValidationException::withMessages(['auth_secret' => __('Escribe el usuario y la contraseña como usuario:contraseña.')]);
        }
        $from = $app ?? self::stillFrom($action, $data['request']['url']);
        if ($from['hidden_url'] !== null) {
            $data['request']['url'] = AgentAction::hostOnly($from['hidden_url']);
        }
        $hash = AgentAction::hashFor($data['kind'], $data['request'], $data['fields'], $data['auth_type'], $data['auth_header'], $secret, $data['response_fields'], $from['hidden_url']);
        if ($app === null && $hash !== $action?->version_hash) {
            $from['template_setup'] = null;   // la cambiaron toda: sus pasos ya no la describen y se abre en el editor de siempre
        }

        return [$data + ['auth_secret' => $secret] + $from, $hash];
    }

    /**
     * El sitio nuevo al que iría la clave guardada, o null. Una clave solo viaja al sitio para el que alguien la escribió: quien puede cambiar la
     * dirección de una acción no tiene por qué conocer su clave, ni poder llevársela a otra parte.
     *
     * @param  array{url: string, test_url: string|null, ...}  $request
     */
    private static function newPlace(AgentAction $action, array $request): ?string
    {
        $before = $action->requestSpec();
        $known = array_map(AgentAction::hostOnly(...), array_filter([$before['url'], $before['test_url']], is_string(...)));
        foreach (array_filter([$request['url'], $request['test_url']], is_string(...)) as $url) {
            if (! in_array(AgentAction::hostOnly($url), $known, true)) {
                $parts = parse_url($url);

                return (string) ($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');
            }
        }

        return null;
    }

    /**
     * Lo que le queda de la lista a una que cambiaron con el editor de siempre. Mientras hable con la misma app, se sigue diciendo qué revisar si
     * falla; y si su dirección era la clave, la de ahora también lo es.
     *
     * @return array{template: string|null, template_setup: array<string, mixed>|null, hidden_url: string|null}
     */
    private static function stillFrom(?AgentAction $action, string $url): array
    {
        if ($action === null || $action->template === null) {
            return ['template' => null, 'template_setup' => null, 'hidden_url' => null];
        }
        $before = $action->requestSpec()['url'];
        $same = AgentAction::hostOnly($url) === AgentAction::hostOnly($before);

        return ['template' => $same ? $action->template : null, 'template_setup' => $same ? $action->template_setup : null,
            'hidden_url' => $action->hidden_url === null || ! $same ? null : ($url === $before ? $action->hidden_url : $url)];
    }

    /**
     * Lo común de guardar una acción de cualquier tipo (0.90.0): el tope, el nombre corto sin repetir, el permiso, su huella, las
     * fallas de antes, las confirmaciones que esperaban y la auditoría.
     *
     * @param  array<string, mixed>  $data  ya revisado: `key`, `name`, `kind`, `when` y lo propio de su tipo. `permission`, solo si lo eligió una persona
     * @param  string  $hash  la huella de lo que hace (`AgentAction::fingerprint`): si cambia, vuelve a borrador hasta revisarla. Si ya se probó
     *                        así antes de guardar (`tested_hash` y `test_result` en `$data`), una encendida sigue encendida
     * @param  (Closure(AgentAction): void)|null  $alongside  lo que se guarda con ella (su hoja): o queda todo o no queda nada
     */
    public function store(Workspace $workspace, ?AgentAction $action, string $type, array $data, string $hash, ?string $userId, ?Closure $alongside = null): AgentAction
    {
        return Cache::lock('igr-agent:actions:'.$workspace->id, 10)->block(5, function () use ($workspace, $action, $type, $data, $hash, $userId, $alongside): AgentAction {
            if (($action === null || ($type === 'mcp' && $action->status === 'paused')) && $this->used($workspace) >= $this->max($workspace)) {
                throw ValidationException::withMessages(['key' => __('Llegaste al tope de :max acciones. Borra las que no uses.', ['max' => $this->max($workspace)])]);
            }
            if (self::taken($workspace->id, (string) $data['key'], $action?->id)) {
                throw ValidationException::withMessages(['key' => __('Ya tienes otra acción con ese nombre corto.')]);
            }
            $before = $action !== null ? self::auditView($action) : null;
            $model = $action ?? new AgentAction(['workspace_id' => $workspace->id, 'status' => 'draft', 'created_by' => $userId, 'uses_count' => 0,
                'fields' => [], 'request' => []]);
            // Pasó de consultar a cambiar algo (o al revés): el permiso de antes era para otra cosa. Nunca queda «sola» sin que alguien lo elija.
            if (! array_key_exists('permission', $data) && $model->exists && $model->kind !== $data['kind']) {
                $data['permission'] = AgentAction::permissionFor((string) $data['kind']);
            }
            $model->fill(['type' => $type, 'updated_by' => $userId] + $data);
            if ($model->version_hash !== $hash) {
                $model->version_hash = $hash;
                // Lo que hace cambió: lo probado ya no vale y, si estaba activa, vuelve a borrador hasta probarla.
                if ($model->status === 'active' && ! $model->testedCurrent()) {
                    $model->status = 'draft';
                }
                // Y las fallas que llevaba eran de lo anterior (0.87.0).
                $model->forceFill(ActionHealth::CLEAN);
            }
            DB::transaction(function () use ($model, $alongside): void {
                $model->save();
                if ($alongside !== null) {
                    $alongside($model);
                }
                // Cambió lo que hace: las confirmaciones que esperaban con la versión de antes ya no valen.
                if ($model->wasChanged('version_hash')) {
                    self::expirePending($model);
                }
            });
            $this->audit->handle('agent.action_saved', $model, ['before' => $before, 'after' => self::auditView($model)], $workspace->id, null, $userId);

            return $model;
        });
    }

    /** Un nombre corto libre a partir del nombre que escribió la persona («Buscar precios» → `buscar_precios`, `buscar_precios_2`…). */
    public static function keyFor(string $workspaceId, string $name): string
    {
        $base = trim(substr(trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(Str::ascii($name))), '_'), 0, 28), '_');
        $base = strlen($base) < 2 ? 'accion' : $base;
        for ($n = 1, $key = $base; self::taken($workspaceId, $key); $key = $base.'_'.(++$n)) {
        }

        return $key;
    }

    private static function taken(string $workspaceId, string $key, ?string $exceptId = null): bool
    {
        return AgentAction::query()->where('workspace_id', $workspaceId)->where('key', $key)->when($exceptId !== null, fn ($q) => $q->where('id', '!=', $exceptId))->exists();
    }

    public function delete(Workspace $workspace, AgentAction $action, ?string $userId): void
    {
        DB::transaction(function () use ($action): void {
            self::expirePending($action);
            $action->forceFill(['status' => 'paused'])->save();
            // Su hoja se deja de usar, pero no se olvida: hace falta para vaciar en ella los datos de quien lo pida (0.90.0).
            SheetLink::query()->where('workspace_id', $action->workspace_id)->where('subject', AgentAction::SHEET_SUBJECT)->where('subject_id', $action->id)->update(['status' => 'off', 'updated_at' => now()]);
            $action->delete();
        });
        $this->audit->handle('agent.action_deleted', $action, ['before' => self::auditView($action)], $workspace->id, null, $userId);
    }

    /** Las confirmaciones pendientes de esta acción vencen (cambió o se borró). */
    public static function expirePending(AgentAction $action): void
    {
        AgentActionRun::query()->where('workspace_id', $action->workspace_id)->where('action_id', $action->id)
            ->where('status', 'awaiting_confirmation')->update(['status' => 'expired', 'updated_at' => now()]);
    }

    /**
     * Lo que va a la auditoría: todo menos el secreto (solo si hay uno).
     *
     * @return array<string, mixed>
     */
    public static function auditView(AgentAction $action): array
    {
        return [
            'key' => $action->key, 'type' => $action->type, 'name' => $action->name, 'kind' => $action->kind, 'permission' => $action->permission, 'status' => $action->status, 'when' => $action->when,
            'fields' => $action->fieldList(), 'request' => $action->requestSpec(), 'auth_type' => $action->auth_type, 'auth_header' => $action->auth_header,
            'auth_configured' => ($action->auth_secret ?? '') !== '', 'response_fields' => $action->responseFieldList(),
            'confirm_template' => $action->confirm_template, 'done_template' => $action->done_template, 'version_hash' => $action->version_hash,
        ] + (($detail = app(ActionRunners::class)->for($action)?->present($action) ?? []) !== [] ? ['detail' => $detail] : []);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  bool  $summed  el resumen para confirmar se arma solo si no lo escribieron
     * @return array{key: string, name: string, kind: string, when: string, fields: list<array<string, mixed>>, request: array<string, mixed>, auth_type: string,
     *               auth_header: string|null, response_fields: list<array{path: string, label: string}>, confirm_template: string|null, done_template: string|null}
     */
    private function validate(array $input, bool $summed): array
    {
        $input['request'] = is_array($input['request'] ?? null) ? $input['request'] : [];
        $input['request']['headers'] = self::headerList($input['request']['headers'] ?? []);
        $data = Validator::make($input, [
            'key' => ['required', 'string', 'regex:'.AgentAction::KEY],
            'name' => ['required', 'string', 'max:'.AgentAction::NAME_MAX],
            'kind' => ['required', Rule::in(AgentAction::KINDS)],
            'when' => ['required', 'string', 'max:'.AgentAction::WHEN_MAX],
            'fields' => ['present', 'array', 'max:'.AgentAction::FIELDS_MAX],
            'fields.*.key' => ['required', 'string', 'regex:'.self::FIELD_KEY, 'distinct', Rule::notIn(self::RESERVED_FIELD_KEYS)],
            'fields.*.label' => ['required', 'string', 'max:60'],
            'fields.*.type' => ['required', Rule::in(AgentAction::FIELD_TYPES)],
            'fields.*.required' => ['sometimes', 'boolean'],
            'fields.*.description' => ['sometimes', 'nullable', 'string', 'max:'.AgentAction::FIELD_DESCRIPTION_MAX],
            'fields.*.options' => ['sometimes', 'nullable', 'array', 'max:'.AgentAction::OPTIONS_MAX],
            'fields.*.options.*' => ['string', 'max:60'],
            'fields.*.from_customer' => ['sometimes', 'boolean'],
            'request.method' => ['required', Rule::in(AgentAction::METHODS)],
            'request.url' => ['required', 'string', 'max:2000'],
            'request.headers' => ['array', 'max:'.AgentAction::HEADERS_MAX],
            'request.headers.*.name' => ['required', 'string', 'regex:'.self::HEADER_NAME],
            'request.headers.*.value' => ['present', 'nullable', 'string', 'max:500'],
            'request.body' => ['sometimes', 'nullable', 'string', 'max:'.AgentAction::BODY_MAX],
            'request.test_url' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'auth_type' => ['sometimes', Rule::in(AgentAction::AUTH_TYPES)],
            'auth_header' => ['sometimes', 'nullable', 'string', 'regex:'.self::HEADER_NAME],
            'auth_secret' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'response_fields' => ['sometimes', 'nullable', 'array', 'max:'.AgentAction::RESPONSE_FIELDS_MAX],
            // Con espacios y signos: hay sistemas que nombran sus datos como los ve la gente («Precio de venta»).
            'response_fields.*.path' => ['required', 'string', 'max:200', 'regex:/^[^{}.\s\x00-\x1F][^{}\x00-\x1F]*$/u'],
            'response_fields.*.label' => ['required', 'string', 'max:40', 'regex:/^[\pL\pN_ ]+$/u', 'distinct'],
            'confirm_template' => ['sometimes', 'nullable', 'string', 'max:'.AgentAction::TEMPLATE_MAX],
            'done_template' => ['sometimes', 'nullable', 'string', 'max:'.AgentAction::TEMPLATE_MAX],
        ], [
            'key.regex' => __('El nombre corto va en minúsculas, sin tildes ni espacios (letras, números y _), de 2 a 32 caracteres.'),
            'fields.*.key.regex' => __('El nombre corto de un dato va en minúsculas, sin tildes ni espacios (letras, números y _).'),
            'fields.*.key.not_in' => __('Ese nombre corto está reservado: usa otro.'),
            'request.headers.*.name.regex' => __('El nombre de un encabezado solo lleva letras, números y guiones.'),
            'response_fields.*.label.regex' => __('El nombre de un dato de la respuesta solo lleva letras, números, espacios y _.'),
        ], [
            'key' => __('el nombre corto'), 'name' => __('el nombre'), 'kind' => __('el tipo'), 'when' => __('cuándo usarla'),
            'fields' => __('los datos'), 'fields.*.key' => __('el nombre corto del dato'), 'fields.*.label' => __('el nombre del dato'),
            'fields.*.type' => __('el tipo del dato'), 'request.method' => __('el método'), 'request.url' => __('la dirección'),
            'request.body' => __('el cuerpo'), 'request.test_url' => __('la dirección de prueba'), 'request.headers.*.name' => __('el encabezado'),
            'auth_type' => __('la autenticación'), 'auth_header' => __('el encabezado de la clave'), 'auth_secret' => __('la clave'),
            'response_fields.*.path' => __('la ruta del dato'), 'response_fields.*.label' => __('el nombre del dato de la respuesta'),
            'confirm_template' => __('el resumen para confirmar'), 'done_template' => __('el mensaje al terminar'),
        ])->validate();

        $kind = (string) $data['kind'];
        $fields = [];
        foreach ((array) $data['fields'] as $i => $f) {
            $type = (string) $f['type'];
            $options = array_values(array_unique(array_filter(array_map(fn ($o) => trim((string) $o), (array) ($f['options'] ?? [])), fn (string $o) => $o !== '')));
            if ($type === 'enum' && $options === []) {
                throw ValidationException::withMessages(["fields.$i.options" => __('Escribe las opciones de la lista.')]);
            }
            $fields[] = [
                'key' => (string) $f['key'], 'label' => trim((string) $f['label']), 'type' => $type, 'required' => (bool) ($f['required'] ?? false),
                'description' => is_string($f['description'] ?? null) && trim($f['description']) !== '' ? trim($f['description']) : null,
                'options' => $type === 'enum' ? $options : [], 'from_customer' => (bool) ($f['from_customer'] ?? false),
            ];
        }
        $responseFields = array_values(array_map(fn (array $r) => ['path' => (string) $r['path'], 'label' => trim((string) $r['label'])], (array) ($data['response_fields'] ?? [])));
        $fieldKeys = array_column($fields, 'key');
        $allowed = [...$fieldKeys, ...ActionTemplate::CONTEXT_VARIABLES];

        // La dirección: pública, HTTPS y sin variables en el host.
        $url = trim((string) $data['request']['url']);
        $testUrl = is_string($data['request']['test_url'] ?? null) && trim($data['request']['test_url']) !== '' ? trim($data['request']['test_url']) : null;
        foreach (['request.url' => $url, 'request.test_url' => $testUrl] as $key => $value) {
            if ($value === null) {
                continue;
            }
            if (ActionTemplate::hostHasPlaceholder($value)) {
                throw ValidationException::withMessages([$key => __('Los datos van en la ruta o en la consulta de la dirección, nunca en el dominio.')]);
            }
            $problem = SafeUrl::problem(ActionTemplate::url($value, array_fill_keys(ActionTemplate::placeholders($value), 'x')));
            if ($problem !== null) {
                throw ValidationException::withMessages([$key => $problem]);
            }
            self::onlyKnown($key, $value, $allowed);
        }

        // Los encabezados: nada de autenticación suelta (va en «Autenticación», cifrada) ni de lo que pone el hub.
        $headers = [];
        foreach ((array) ($data['request']['headers'] ?? []) as $i => $h) {
            $name = (string) $h['name'];
            $lower = strtolower($name);
            if (in_array($lower, self::RESERVED_HEADERS, true) || collect(self::SECRET_WORDS)->contains(fn (string $w) => str_contains($lower, $w))) {
                throw ValidationException::withMessages(["request.headers.$i.name" => __('Ese encabezado no va aquí: la clave o el token se escriben en «Autenticación», que se guarda cifrada.')]);
            }
            $value = (string) ($h['value'] ?? '');
            if (str_contains($value, '{{')) {
                throw ValidationException::withMessages(["request.headers.$i.value" => __('Los encabezados no llevan datos del chat: ponlos en la dirección o en el cuerpo.')]);
            }
            $headers[$name] = $value;
        }
        if (count(array_unique(array_map('strtolower', array_keys($headers)))) !== count($headers)) {
            throw ValidationException::withMessages(['request.headers' => __('Hay dos encabezados con el mismo nombre.')]);
        }

        // El cuerpo: JSON válido con los valores de ejemplo. Un GET no lleva cuerpo.
        $method = (string) $data['request']['method'];
        $body = is_string($data['request']['body'] ?? null) && trim($data['request']['body']) !== '' ? trim($data['request']['body']) : null;
        if ($method === 'GET') {
            $body = null;
        }
        if ($body !== null) {
            self::onlyKnown('request.body', $body, $allowed);
            $sample = ActionTemplate::body($body, self::sampleValues($fields));
            json_decode($sample);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw ValidationException::withMessages(['request.body' => __('El cuerpo debe ser JSON válido. Escribe cada dato entre comillas, como "guia": "{{guia}}".')]);
            }
        }

        $authType = (string) ($data['auth_type'] ?? 'none');
        $authHeader = $authType === 'header' && is_string($data['auth_header'] ?? null) && $data['auth_header'] !== '' ? (string) $data['auth_header'] : null;
        if ($authType === 'header' && $authHeader === null) {
            throw ValidationException::withMessages(['auth_header' => __('Escribe el nombre del encabezado que lleva la clave (p. ej. X-Api-Key).')]);
        }
        if ($authHeader !== null && in_array(strtolower($authHeader), ['cookie', 'host', 'content-length', 'content-type', 'idempotency-key', 'x-igr-action'], true)) {
            throw ValidationException::withMessages(['auth_header' => __('Ese encabezado no puede llevar la clave.')]);
        }

        $confirm = is_string($data['confirm_template'] ?? null) && trim($data['confirm_template']) !== '' ? trim($data['confirm_template']) : null;
        $done = is_string($data['done_template'] ?? null) && trim($data['done_template']) !== '' ? trim($data['done_template']) : null;
        if ($kind === 'write' && $confirm === null && ! $summed) {
            throw ValidationException::withMessages(['confirm_template' => __('Escribe el resumen que el cliente confirma antes del cambio.')]);
        }
        if ($confirm !== null) {
            self::onlyKnown('confirm_template', $confirm, $allowed);
        }
        if ($done !== null) {
            $labels = array_column($responseFields, 'label');
            foreach (ActionTemplate::placeholders($done) as $name) {
                $isAnswer = str_starts_with($name, 'respuesta.') && ($labels === [] || in_array(substr($name, 10), $labels, true));
                if (! $isAnswer && ! in_array($name, $allowed, true)) {
                    throw ValidationException::withMessages(['done_template' => __('«:name» no es un dato de esta acción.', ['name' => '{{'.$name.'}}'])]);
                }
            }
        }

        return [
            'key' => (string) $data['key'], 'name' => trim((string) $data['name']), 'kind' => $kind, 'when' => trim((string) $data['when']), 'fields' => $fields,
            'request' => ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body, 'test_url' => $testUrl],
            'auth_type' => $authType, 'auth_header' => $authHeader, 'response_fields' => $responseFields, 'confirm_template' => $confirm,
            'done_template' => $kind === 'write' || $done !== null ? $done : null,
        ];
    }

    /** @param  list<string>  $allowed */
    private static function onlyKnown(string $key, string $text, array $allowed): void
    {
        foreach (ActionTemplate::placeholders($text) as $name) {
            if (! in_array($name, $allowed, true)) {
                throw ValidationException::withMessages([$key => __('«:name» no es un dato de esta acción.', ['name' => '{{'.$name.'}}'])]);
            }
        }
    }

    /**
     * Valores de ejemplo de cada tipo (para revisar que el cuerpo queda en JSON válido).
     *
     * @param  list<array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    private static function sampleValues(array $fields): array
    {
        $values = array_fill_keys(ActionTemplate::CONTEXT_VARIABLES, 'x');
        foreach ($fields as $f) {
            $values[(string) $f['key']] = match ($f['type']) {
                'number' => 1.5, 'integer' => 1, 'boolean' => true, 'date' => '2026-01-01',
                'enum' => (string) ($f['options'][0] ?? 'x'), default => 'x',
            };
        }

        return $values;
    }

    /**
     * Los encabezados como lista `[{name, value}]`: el estudio puede mandarlos así o como objeto `{nombre: valor}`.
     *
     * @return list<array{name: mixed, value: mixed}>
     */
    private static function headerList(mixed $headers): array
    {
        if (! is_array($headers)) {
            return [];
        }
        if (array_is_list($headers)) {
            return array_values(array_map(fn ($h) => is_array($h) ? ['name' => $h['name'] ?? null, 'value' => $h['value'] ?? null] : ['name' => null, 'value' => null], $headers));
        }
        $out = [];
        foreach ($headers as $name => $value) {
            $out[] = ['name' => (string) $name, 'value' => $value];
        }

        return $out;
    }
}
