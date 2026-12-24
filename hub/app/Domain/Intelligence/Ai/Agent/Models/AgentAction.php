<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Models;

use App\Domain\Sheets\Models\SheetLink;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Una acción propia del agente (0.22.0, docs/diseno/acciones-revisor.md §3.1): una llamada HTTP a un sistema del negocio
 * que el agente usa como herramienta `action_<key>`. `read` consulta y responde con el dato; `write` cambia algo y
 * siempre espera la confirmación del cliente. El secreto (`auth_secret`) va cifrado y nunca sale por la API. Borrar es
 * suave: sus ejecuciones conservan el nombre.
 *
 * Desde la 0.90.0 no toda acción es una llamada: `type` dice quién la hace (`Runners\ActionRunner`) y `permission`, qué hace falta
 * para hacerla. Que cambie algo (`kind = write`) ya no decide si pregunta: eso lo dice el permiso, que nace preguntando.
 *
 * Una hecha desde la lista (0.90.0, `Gallery\ActionGallery`) dice de cuál salió (`template`) y qué se eligió al configurarla
 * (`template_setup`), para volver a mostrarlo. Si la dirección es la clave (Slack, Zapier), va cifrada en `hidden_url` y en `request.url` queda
 * solo de quién es: la completa la da `callUrl()` y nunca sale por la API.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $key
 * @property string $type http | sheet_lookup | sheet_append | mcp (0.90.0)
 * @property string|null $agent_app_id la app de una `mcp` (0.90.0, `AgentApps\Models\AgentApp`)
 * @property string|null $template de qué acción de la lista salió (0.90.0)
 * @property array<string, mixed>|null $template_setup lo que se eligió para armarla, sin claves; vacío si después la cambiaron toda (0.90.0)
 * @property string $name
 * @property string $kind read | write
 * @property string $permission alone | customer | team (0.90.0). Apagada no es un permiso: es `status` (`mode()`)
 * @property string $when
 * @property list<array{key: string, label: string, type: string, required: bool, description: string|null, options: list<string>, from_customer: bool}> $fields
 * @property array{method: string, url: string, headers: array<string, string>, body: string|null, test_url: string|null} $request
 * @property string|null $hidden_url la dirección completa cuando ella es la clave (0.90.0)
 * @property string $auth_type none | bearer | header | basic
 * @property string|null $auth_header
 * @property string|null $auth_secret
 * @property list<array{path: string, label: string}>|null $response_fields
 * @property string|null $confirm_template
 * @property string|null $done_template
 * @property string $status draft | active | paused
 * @property string $version_hash
 * @property string|null $tested_hash
 * @property Carbon|null $tested_at
 * @property array<string, mixed>|null $test_result
 * @property int $uses_count
 * @property Carbon|null $last_used_at
 * @property int $fail_streak fallas seguidas del sistema del negocio (0.87.0, `ActionHealth`: solo ahí se escriben estas siete)
 * @property string|null $fail_error
 * @property int|null $fail_status
 * @property string|null $fail_hint por qué falló, dicho por quien la hace (0.90.0, `ActionOutcome::$hint`)
 * @property Carbon|null $failed_at
 * @property Carbon|null $down_since pausada porque falló, desde esta hora
 * @property Carbon|null $down_until no se ofrece hasta esta hora
 * @property string|null $created_by
 * @property string|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read SheetLink|null $sheetLink la hoja que usa, si es de hojas
 */
class AgentAction extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid, SoftDeletes;

    public const ID_PREFIX = 'aga';

    public const TOOL_PREFIX = 'action_';

    public const KEY = '/^[a-z0-9_]{2,32}$/';

    public const KINDS = ['read', 'write'];

    /** Quién la hace: una llamada propia, buscar o anotar en una hoja, o la herramienta de otra app. */
    public const TYPES = ['http', 'sheet_lookup', 'sheet_append', 'mcp'];

    /** Qué hace falta para hacerla: nada (la usa sola), que el cliente confirme o que el equipo la autorice. */
    public const PERMISSIONS = ['alone', 'customer', 'team'];

    /** Cómo la nombra su hoja (`sheet_links.subject`). */
    public const SHEET_SUBJECT = 'action';

    public const STATUSES = ['draft', 'active', 'paused'];

    public const FIELD_TYPES = ['string', 'number', 'integer', 'boolean', 'date', 'enum'];

    public const METHODS = ['GET', 'POST', 'PUT', 'PATCH'];

    public const AUTH_TYPES = ['none', 'bearer', 'header', 'basic'];

    public const NAME_MAX = 60;

    public const WHEN_MAX = 600;

    public const TEMPLATE_MAX = 300;

    public const FIELDS_MAX = 8;

    public const FIELD_DESCRIPTION_MAX = 200;

    public const OPTIONS_MAX = 20;

    public const HEADERS_MAX = 10;

    public const BODY_MAX = 4096;

    public const RESPONSE_FIELDS_MAX = 20;

    protected $table = 'ai_agent_actions';

    protected $fillable = ['workspace_id', 'key', 'type', 'template', 'template_setup', 'name', 'kind', 'permission', 'when', 'fields', 'request', 'hidden_url', 'auth_type', 'auth_header', 'auth_secret', 'response_fields',
        'confirm_template', 'done_template', 'status', 'version_hash', 'tested_hash', 'tested_at', 'test_result', 'uses_count', 'last_used_at', 'created_by', 'updated_by', 'agent_app_id'];

    protected $hidden = ['auth_secret', 'hidden_url'];

    /** @var array<string, mixed> */
    protected $attributes = ['type' => 'http'];

    protected static function booted(): void
    {
        static::creating(function (self $action): void {
            $action->permission ??= self::permissionFor((string) $action->kind);
        });
    }

    protected function casts(): array
    {
        return [
            'fields' => 'array',
            'request' => 'array',
            'auth_secret' => 'encrypted',
            'hidden_url' => 'encrypted',
            'template_setup' => 'array',
            'response_fields' => 'array',
            'test_result' => 'array',
            'tested_at' => 'datetime',
            'last_used_at' => 'datetime',
            'uses_count' => 'integer',
            'fail_streak' => 'integer',
            'fail_status' => 'integer',
            'failed_at' => 'datetime',
            'down_since' => 'datetime',
            'down_until' => 'datetime',
        ];
    }

    /**
     * La hoja que usa (0.90.0). Quien muestra varias acciones la trae con ellas (`with('sheetLink')`).
     *
     * @return HasOne<SheetLink, $this>
     */
    public function sheetLink(): HasOne
    {
        return $this->hasOne(SheetLink::class, 'subject_id')->where('subject', self::SHEET_SUBJECT);
    }

    /** A dónde se llama de verdad: la dirección oculta, si la tiene. Nunca sale por la API ni en un registro. */
    public function callUrl(): string
    {
        return (string) ($this->hidden_url ?? '') !== '' ? (string) $this->hidden_url : $this->requestSpec()['url'];
    }

    public function toolName(): string
    {
        return self::TOOL_PREFIX.$this->key;
    }

    /** Con qué permiso nace: consultar, sola; cambiar algo, preguntando. Solo una persona elige que cambie algo sin preguntar. */
    public static function permissionFor(string $kind): string
    {
        return $kind === 'read' ? 'alone' : 'customer';
    }

    /** Lo que muestra el selector de cada acción: su permiso o «Apagada» (0.90.0). */
    public function mode(): string
    {
        return $this->status === 'active' ? $this->permission : 'off';
    }

    /** ¿La última prueba pasó con la llamada de ahora? (sin eso no se activa) */
    public function testedCurrent(): bool
    {
        return $this->tested_hash !== null && hash_equals($this->tested_hash, $this->version_hash) && (bool) (($this->test_result ?? [])['ok'] ?? false);
    }

    /**
     * Los campos con sus valores por defecto.
     *
     * @return list<array{key: string, label: string, type: string, required: bool, description: string|null, options: list<string>, from_customer: bool}>
     */
    public function fieldList(): array
    {
        $out = [];
        foreach ((array) ($this->fields ?? []) as $f) {
            if (! is_array($f) || ! is_string($f['key'] ?? null)) {
                continue;
            }
            $out[] = [
                'key' => $f['key'],
                'label' => (string) ($f['label'] ?? $f['key']),
                'type' => in_array($f['type'] ?? null, self::FIELD_TYPES, true) ? (string) $f['type'] : 'string',
                'required' => (bool) ($f['required'] ?? false),
                'description' => is_string($f['description'] ?? null) && $f['description'] !== '' ? $f['description'] : null,
                'options' => array_values(array_map('strval', (array) ($f['options'] ?? []))),
                'from_customer' => (bool) ($f['from_customer'] ?? false),
            ];
        }

        return $out;
    }

    /**
     * La llamada con sus valores por defecto.
     *
     * @return array{method: string, url: string, headers: array<string, string>, body: string|null, test_url: string|null}
     */
    public function requestSpec(): array
    {
        $r = (array) ($this->request ?? []);
        $headers = [];
        foreach ((array) ($r['headers'] ?? []) as $name => $value) {
            $headers[(string) $name] = (string) $value;
        }

        return [
            'method' => in_array($r['method'] ?? null, self::METHODS, true) ? (string) $r['method'] : 'GET',
            'url' => (string) ($r['url'] ?? ''),
            'headers' => $headers,
            'body' => is_string($r['body'] ?? null) && $r['body'] !== '' ? $r['body'] : null,
            'test_url' => is_string($r['test_url'] ?? null) && $r['test_url'] !== '' ? $r['test_url'] : null,
        ];
    }

    /** @return list<array{path: string, label: string}> */
    public function responseFieldList(): array
    {
        $out = [];
        foreach ((array) ($this->response_fields ?? []) as $f) {
            if (is_array($f) && is_string($f['path'] ?? null) && $f['path'] !== '') {
                $out[] = ['path' => $f['path'], 'label' => is_string($f['label'] ?? null) && $f['label'] !== '' ? $f['label'] : $f['path']];
            }
        }

        return $out;
    }

    /**
     * La huella de una acción que no es una llamada (0.90.0): lo que, si cambia, obliga a revisarla otra vez.
     *
     * @param  array<array-key, mixed>  $parts
     */
    public static function fingerprint(string $type, array $parts): string
    {
        return sha1((string) json_encode([$type, $parts], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * La huella de todo lo que cambia la llamada (y lo que se lee de la respuesta): si cambia, hay que volver a probarla.
     *
     * @param  array<string, mixed>  $request
     * @param  list<array<string, mixed>>  $fields
     * @param  list<array<string, mixed>>  $responseFields
     * @param  string|null  $hiddenUrl  la dirección completa si va oculta (0.90.0); sin ella, la huella es la de siempre
     */
    public static function hashFor(string $kind, array $request, array $fields, string $authType, ?string $authHeader, ?string $secret, array $responseFields, ?string $hiddenUrl = null): string
    {
        $fieldShape = array_map(fn (array $f) => [$f['key'] ?? null, $f['type'] ?? null, $f['options'] ?? []], $fields);

        return sha1((string) json_encode([$kind, $request, $fieldShape, $authType, $authHeader, $secret !== null ? hash('sha256', $secret) : null, $responseFields,
            ...($hiddenUrl === null ? [] : [hash('sha256', $hiddenUrl)])], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** De quién es una dirección, sin lo demás: `https://hooks.slack.com/`. */
    public static function hostOnly(string $url): string
    {
        $parts = parse_url($url);
        $port = is_array($parts) ? $parts['port'] ?? null : null;

        return is_array($parts) && isset($parts['host']) ? strtolower(($parts['scheme'] ?? 'https').'://'.$parts['host']).($port === null ? '' : ':'.$port).'/' : '';
    }
}
