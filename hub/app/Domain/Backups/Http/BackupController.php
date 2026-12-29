<?php

declare(strict_types=1);

namespace App\Domain\Backups\Http;

use App\Domain\Backups\Drive\DriveAuthorization;
use App\Domain\Backups\Support\BackupHealth;
use App\Domain\Backups\Support\BackupRules;
use App\Domain\Backups\Support\BackupSchedule;
use App\Domain\Backups\Support\BackupState;
use App\Domain\Connections\Support\GoogleProject;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Support\Net\SafeUrl;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Plataforma → Copias de seguridad (docs/despliegue.md §6). Solo superadmin con 2FA (EnsurePlatformAdmin).
 *
 * El panel **no** toca el servidor: deja un pedido en `shared/state/backup-request.json` y lo atiende
 * `growth-backup-dispatch` (root), que vuelve a validar todo, guarda el destino en `/etc/growth` (0600) y publica el
 * estado sin secretos. La contraseña del Storage Box, las claves de S3 y la frase de cifrado solo pasan por el pedido:
 * nunca se guardan del lado de la app ni salen en las respuestas o en la auditoría. El permiso de Google Drive tampoco
 * (`DriveAuthorization`, 0.80.0).
 */
final class BackupController
{
    public function __construct(
        private readonly BackupState $state,
        private readonly BackupSchedule $schedule,
        private readonly BackupHealth $health,
    ) {}

    /** GET /api/platform/backups */
    public function show(): JsonResponse
    {
        return response()->json($this->payload());
    }

    /** PUT /api/platform/backups/settings: destino, retención, heartbeats y secretos; pide la contraseña del panel. */
    public function saveSettings(Request $request, RecordAuditLog $audit): JsonResponse
    {
        // Sin tipo es SFTP, como antes de la 0.80.0.
        $type = $request->input('type') ?? 'sftp';
        $data = $request->validate([
            'type' => ['nullable', 'string', 'in:'.implode(',', BackupRules::TYPES)],
            ...match ($type) {
                's3' => [
                    'provider' => ['required', 'string', 'in:'.implode(',', array_keys(BackupRules::S3_PROVIDERS))],
                    'bucket' => ['required', 'string', 'regex:'.BackupRules::BUCKET],
                    'path' => ['required', 'string', 'max:330', 'regex:'.BackupRules::PATH],
                    'region' => ['nullable', 'required_if:provider,'.implode(',', BackupRules::S3_WITH_REGION), 'string', 'regex:'.BackupRules::REGION],
                    'endpoint' => ['nullable', 'string', 'max:253'],
                    'access_key' => ['nullable', 'required_with:secret_key', 'string', 'regex:'.BackupRules::ACCESS_KEY],
                    'secret_key' => ['nullable', 'required_with:access_key', 'string', 'regex:'.BackupRules::SECRET_KEY],
                ],
                'drive' => ['path' => ['required', 'string', 'max:330', 'regex:'.BackupRules::DRIVE_PATH]],
                default => [
                    'host' => ['required', 'string', 'max:253', 'regex:'.BackupRules::HOST],
                    'port' => ['required', 'integer', 'between:1,65535'],
                    'user' => ['required', 'string', 'max:64', 'regex:'.BackupRules::USER],
                    'path' => ['required', 'string', 'max:330', 'regex:'.BackupRules::PATH],
                    'auth' => ['required', 'string', 'in:key,password'],
                ],
            },
            'keep_days' => ['required', 'integer', 'between:1,365'],
            'heartbeats' => ['nullable', 'array:mariadb,clickhouse,verify'],
            'heartbeats.*' => ['nullable', 'string', 'max:300', 'regex:'.BackupRules::HEARTBEAT],
            'clear_heartbeats' => ['nullable', 'array'],
            'clear_heartbeats.*' => ['string', 'in:'.implode(',', BackupState::JOBS)],
            'current_password' => ['required', 'string', 'max:200'],
        ]);
        // Los secretos se leen del cuerpo tal cual llegó: el recorte de espacios de Laravel cambiaría la frase de
        // cifrado sin avisar, y sin la frase exacta las copias no se pueden leer.
        $password = $type === 'sftp' ? $this->rawSecret($request, 'password') : null;
        $encryption = $this->rawSecret($request, 'encryption_password');
        $this->validateSecret('password', $password, 1);
        $this->validateSecret('encryption_password', $encryption, BackupRules::ENCRYPTION_MIN);

        $user = $this->confirmedAdmin($request, $data['current_password']);
        if ($user instanceof JsonResponse) {
            return $user;
        }
        $status = $this->state->status();
        $stored = $status['secrets'] ?? [];
        [$config, $secrets] = match ($type) {
            's3' => $this->s3($data, $status),
            'drive' => $this->drive($data, $status),
            default => $this->sftp($data, $status, $password),
        };
        if ($encryption === null && ! (bool) ($stored['encryption'] ?? false)) {
            throw ValidationException::withMessages(['encryption_password' => __('Escribe una frase de cifrado para las copias y guárdala en un lugar seguro.')]);
        }
        if ($this->state->busy()) {
            return $this->busyResponse();
        }

        // Heartbeats: una URL la pone, "" la quita (clear_heartbeats) y null deja la que había.
        $heartbeats = [];
        $clear = (array) ($data['clear_heartbeats'] ?? []);
        foreach (BackupState::JOBS as $job) {
            $url = $data['heartbeats'][$job] ?? null;
            $heartbeats[$job] = in_array($job, $clear, true) ? '' : (is_string($url) && $url !== '' ? $url : null);
        }

        $config['keep_days'] = (int) $data['keep_days'];
        $id = $this->state->send($user, 'configure', [
            'config' => ['type' => $type, ...$config, 'heartbeats' => $heartbeats],
            'secrets' => [...$secrets, 'encryption_password' => $encryption],
        ]);
        $audit->handle('platform.backups_configured', null, [
            'request' => $id,
            'type' => $type,
            ...$config,
            ...($type === 'sftp' ? ['password_changed' => $secrets['password'] !== null] : []),
            ...($type === 's3' ? ['keys_changed' => $secrets['access_key'] !== null] : []),
            'encryption_changed' => $encryption !== null,
            'heartbeats' => array_map(fn (?string $v): string => $v === null ? 'keep' : ($v === '' ? 'removed' : 'set'), $heartbeats),
        ], null, null, (string) $user->getKey());

        return response()->json($this->payload(), 202);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $status
     * @return array{0: array<string, mixed>, 1: array<string, string|null>} la configuración y los secretos del pedido
     */
    private function sftp(array $data, ?array $status, ?string $password): array
    {
        if ($data['auth'] === 'password' && $password === null && ! (bool) ($status['secrets']['password'] ?? false)) {
            throw ValidationException::withMessages(['password' => __('Escribe la contraseña del servidor de copias.')]);
        }

        return [
            ['host' => $data['host'], 'port' => (int) $data['port'], 'user' => $data['user'], 'path' => $data['path'], 'auth' => $data['auth']],
            ['password' => $data['auth'] === 'password' ? $password : null],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $status
     * @return array{0: array<string, mixed>, 1: array<string, string|null>}
     */
    private function s3(array $data, ?array $status): array
    {
        $provider = (string) $data['provider'];
        $endpoint = $this->str($data['endpoint'] ?? null);
        // «Otro» puede ser cualquier servidor: además del nombre, su dirección tiene que llevar a una IP pública.
        if (! BackupRules::s3Endpoint($provider, $endpoint) || ($provider === 'other' && ! SafeUrl::resolvesPublic('https://'.$endpoint))) {
            throw ValidationException::withMessages(['endpoint' => __('Escribe la dirección pública del servicio, sin https:// ni carpetas (por ejemplo, s3.ejemplo.com).')]);
        }
        $access = $this->str($data['access_key'] ?? null);
        $secret = $this->str($data['secret_key'] ?? null);
        // Las claves guardadas son de un servicio: con otro hay que escribir las suyas.
        $saved = (bool) ($status['secrets']['s3'] ?? false) && ($status['destination']['provider'] ?? null) === $provider;
        if ($access === null && ! $saved) {
            throw ValidationException::withMessages(['access_key' => __('Escribe la clave de acceso y la clave secreta.')]);
        }

        return [
            ['provider' => $provider, 'bucket' => $data['bucket'], 'path' => $data['path'], 'region' => $provider === 'r2' ? 'auto' : $this->str($data['region'] ?? null), 'endpoint' => $endpoint],
            ['access_key' => $access, 'secret_key' => $secret],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $status
     * @return array{0: array<string, mixed>, 1: array<string, string|null>}
     */
    private function drive(array $data, ?array $status): array
    {
        if (! is_array($status['drive'] ?? null)) {
            throw ValidationException::withMessages(['type' => __('Primero conecta tu cuenta de Google Drive.')]);
        }

        return [['path' => $data['path']], []];
    }

    /** POST /api/platform/backups/drive/connect {current_password, workspace?}: la dirección de Google para dar el permiso (0.80.0). */
    public function connectDrive(Request $request, DriveAuthorization $drive): JsonResponse
    {
        // El negocio abierto en el panel: a ese vuelve después de Google.
        $data = $request->validate(['current_password' => ['required', 'string', 'max:200'], 'workspace' => ['nullable', 'string', 'regex:/^ws_[0-9A-Z]{26}$/D']]);
        $user = $this->confirmedAdmin($request, $data['current_password']);
        if ($user instanceof JsonResponse) {
            return $user;
        }
        if (! $drive->configured()) {
            return response()->json(['error' => 'google_app_missing', 'message' => __('Falta la app de Google de la plataforma. Configúrala en Plataforma → Ajustes → Google.')], 422);
        }
        if ($this->state->busy()) {
            return $this->busyResponse();
        }

        return response()->json(['url' => $drive->url($user, $this->str($data['workspace'] ?? null))]);
    }

    /** POST /api/platform/backups/test */
    public function test(Request $request, RecordAuditLog $audit): JsonResponse
    {
        return $this->simple($request, $audit, 'test', 'platform.backups_test_requested');
    }

    /** POST /api/platform/backups/run: una copia ahora (MariaDB y después ClickHouse). */
    public function run(Request $request, RecordAuditLog $audit): JsonResponse
    {
        return $this->simple($request, $audit, 'backup_now', 'platform.backups_run_requested');
    }

    /** POST /api/platform/backups/refresh: que root vuelva a publicar el estado. */
    public function refresh(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['error' => 'forbidden'], 403);
        }
        if ($this->state->busy()) {
            return $this->busyResponse();
        }
        $this->state->send($user, 'refresh');

        return response()->json($this->payload(), 202);
    }

    /** POST /api/platform/backups/copies: que root lea el destino y publique las copias que hay (0.97.0). Solo lee. */
    public function copies(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['error' => 'forbidden'], 403);
        }
        if (! (bool) ($this->state->status()['configured'] ?? false)) {
            return response()->json(['error' => 'not_configured', 'message' => __('Primero guarda el destino de las copias.')], 422);
        }
        if ($this->state->busy()) {
            return $this->busyResponse();
        }
        $this->state->send($user, 'list_copies');

        return response()->json($this->payload(), 202);
    }

    /** POST /api/platform/backups/install-key {password, current_password}: la contraseña del servidor SFTP, una vez. */
    public function installKey(Request $request, RecordAuditLog $audit): JsonResponse
    {
        $data = $request->validate(['current_password' => ['required', 'string', 'max:200']]);
        $password = $this->rawSecret($request, 'password');
        if ($password === null) {
            throw ValidationException::withMessages(['password' => __('Escribe la contraseña del servidor de copias.')]);
        }
        $this->validateSecret('password', $password, 1);
        $user = $this->confirmedAdmin($request, $data['current_password']);
        if ($user instanceof JsonResponse) {
            return $user;
        }
        $destination = $this->state->status()['destination'] ?? null;
        if (! is_array($destination)) {
            return response()->json(['error' => 'not_configured', 'message' => __('Primero guarda el destino de las copias.')], 422);
        }
        if (($destination['type'] ?? 'sftp') !== 'sftp') {
            return response()->json(['error' => 'auth_not_key', 'message' => __('Este destino no usa llave SSH.')], 422);
        }
        if (($destination['auth'] ?? null) !== 'key') {
            return response()->json(['error' => 'auth_not_key', 'message' => __('El destino entra con contraseña: cámbialo a llave SSH para instalarla.')], 422);
        }
        if ($this->state->busy()) {
            return $this->busyResponse();
        }
        $id = $this->state->send($user, 'install_key', ['secrets' => ['password' => $password]]);
        $audit->handle('platform.backups_key_install_requested', null, ['request' => $id], null, null, (string) $user->getKey());

        return response()->json($this->payload(), 202);
    }

    private function simple(Request $request, RecordAuditLog $audit, string $action, string $auditAction): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['error' => 'forbidden'], 403);
        }
        if (! (bool) ($this->state->status()['configured'] ?? false)) {
            return response()->json(['error' => 'not_configured', 'message' => __('Primero guarda el destino de las copias.')], 422);
        }
        if ($this->state->busy()) {
            return $this->busyResponse();
        }
        $id = $this->state->send($user, $action);
        $audit->handle($auditAction, null, ['request' => $id], null, null, (string) $user->getKey());

        return response()->json($this->payload(), 202);
    }

    private function confirmedAdmin(Request $request, string $password): User|JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User || ! Hash::check($password, (string) $user->getAuthPassword())) {
            return response()->json(['error' => 'invalid_password', 'message' => __('La contraseña no es correcta.')], 422);
        }

        return $user;
    }

    private function busyResponse(): JsonResponse
    {
        return response()->json(['error' => 'backup_request_in_progress', 'message' => __('El servidor está atendiendo otro pedido de las copias. Espera unos segundos.')], 409);
    }

    /** El secreto como llegó en el JSON (sin recortes); null si no vino o vino vacío. */
    private function rawSecret(Request $request, string $key): ?string
    {
        $body = json_decode((string) $request->getContent(), true);
        $value = is_array($body) ? ($body[$key] ?? null) : $request->input($key);
        if ($value !== null && ! is_string($value)) {
            throw ValidationException::withMessages([$key => __('validation.string', ['attribute' => __("validation.attributes.{$key}")])]);
        }

        return $value === null || $value === '' ? null : $value;
    }

    private function validateSecret(string $key, ?string $value, int $min): void
    {
        if ($value === null) {
            return;
        }
        if (mb_strlen($value) < $min || mb_strlen($value) > BackupRules::SECRET_MAX) {
            throw ValidationException::withMessages([$key => $key === 'encryption_password'
                ? __('La frase de cifrado debe tener entre :min y :max caracteres.', ['min' => $min, 'max' => BackupRules::SECRET_MAX])
                : __('La contraseña debe tener como mucho :max caracteres.', ['max' => BackupRules::SECRET_MAX])]);
        }
        if (preg_match(BackupRules::NO_CONTROL, $value) !== 1) {
            throw ValidationException::withMessages([$key => __('No uses saltos de línea ni tabuladores.')]);
        }
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        $status = $this->state->status();
        $jobs = [];
        foreach (BackupState::JOBS as $job) {
            $jobs[$job] = $this->job($this->state->job($job));
        }

        return [
            'answered' => $status !== null,
            'updated_at' => $this->str($status['updated_at'] ?? null),
            'configured' => (bool) ($status['configured'] ?? false),
            'managed' => (bool) ($status['managed'] ?? false),
            'manual_remote' => $this->str($status['manual_remote'] ?? null),
            'destination' => $this->destination($status['destination'] ?? null),
            'secrets' => [
                'password' => (bool) ($status['secrets']['password'] ?? false),
                'encryption' => (bool) ($status['secrets']['encryption'] ?? false),
                's3' => (bool) ($status['secrets']['s3'] ?? false),
            ],
            // La cuenta de Google conectada (solo su correo), si la plataforma tiene su app de Google (0.80.0) y el número de su
            // proyecto, para que los enlaces de los pasos abran la consola ahí (0.81.0).
            'drive' => [
                'app_configured' => app(DriveAuthorization::class)->configured(),
                'project' => GoogleProject::number(),
                'connected' => is_array($status['drive'] ?? null),
                'account' => $this->str($status['drive']['account'] ?? null),
                'connected_at' => $this->str($status['drive']['connected_at'] ?? null),
            ],
            'heartbeats' => array_combine(BackupState::JOBS, array_map(
                fn (string $job): bool => (bool) ($status['heartbeats'][$job] ?? false),
                BackupState::JOBS,
            )),
            'timers_enabled' => isset($status['timers_enabled']) ? (bool) $status['timers_enabled'] : null,
            'ssh_key' => is_array($status['ssh_key'] ?? null) && is_string($status['ssh_key']['public'] ?? null) ? [
                'public' => $status['ssh_key']['public'],
                'fingerprint' => $this->str($status['ssh_key']['fingerprint'] ?? null),
                'created_at' => $this->str($status['ssh_key']['created_at'] ?? null),
            ] : null,
            'host_key' => is_array($status['host_key'] ?? null) ? ['fingerprint' => $this->str($status['host_key']['fingerprint'] ?? null)] : null,
            'last_request' => $this->pick($status['last_request'] ?? null, ['id', 'action', 'requested_by', 'state', 'code', 'message', 'started_at', 'finished_at']),
            'last_test' => $this->lastTest($status['last_test'] ?? null),
            'jobs' => $jobs,
            // ¿Viajan las llaves que abren los datos y se comprobó que la copia se puede leer? (0.84.0). Nunca trae una llave.
            'keys' => $this->health->keys(),
            // Las copias que se pueden restaurar y, si se restauró una, cómo quedó (0.97.0). El panel no restaura: muestra el comando.
            'copies' => $this->copyList($this->state->copies()),
            'restored' => $this->restored($this->state->restore()),
            'schedule' => $this->schedule->next(),
            'pending' => $this->state->pending(),
            'busy' => $this->state->busy(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function destination(mixed $d): ?array
    {
        if (! is_array($d)) {
            return null;
        }

        $keep = is_int($d['keep_days'] ?? null) ? $d['keep_days'] : null;
        $text = fn (string ...$keys): array => array_combine($keys, array_map(fn (string $k): ?string => $this->str($d[$k] ?? null), $keys));

        return match ($d['type'] ?? 'sftp') {
            's3' => ['type' => 's3', ...$text('provider', 'bucket', 'path', 'region', 'endpoint', 'access_key_hint'), 'keep_days' => $keep],
            'drive' => ['type' => 'drive', ...$text('path'), 'keep_days' => $keep],
            default => [
                'type' => 'sftp',
                ...$text('host', 'user', 'path'),
                'port' => is_int($d['port'] ?? null) ? $d['port'] : null,
                'auth' => ($d['auth'] ?? null) === 'password' ? 'password' : 'key',
                'keep_days' => $keep,
            ],
        };
    }

    /**
     * @param  array<string, mixed>|null  $c
     * @return array{updated_at: string|null, items: list<array{stamp: string, at: string, size_bytes: int|null, keys: bool, events: bool}>|null, error: array<string, string|null>|null}|null
     */
    private function copyList(?array $c): ?array
    {
        if ($c === null) {
            return null;
        }
        $items = null;
        if (is_array($c['copies'] ?? null)) {
            $items = [];
            foreach ($c['copies'] as $copy) {
                // El nombre va dentro de un comando de consola: solo pasa si es exactamente el de una copia.
                if (! is_array($copy) || ! is_string($copy['stamp'] ?? null) || preg_match('/^\d{8}T\d{6}Z$/D', $copy['stamp']) !== 1) {
                    continue;
                }
                $at = CarbonImmutable::createFromFormat('!Ymd\THis\Z', $copy['stamp'], 'UTC');
                if ($at === null) {
                    continue;
                }
                $items[] = [
                    'stamp' => $copy['stamp'],
                    'at' => $at->toIso8601String(),
                    'size_bytes' => is_int($copy['size_bytes'] ?? null) ? $copy['size_bytes'] : null,
                    'keys' => (bool) ($copy['keys'] ?? false),
                    'events' => is_string($copy['events'] ?? null),
                ];
            }
        }

        return ['updated_at' => $this->str($c['updated_at'] ?? null), 'items' => $items, 'error' => $this->pick($c['error'] ?? null, ['code', 'message', 'at'])];
    }

    /**
     * Una restauración sin cerrar: lo de antes sigue guardado en el servidor y ocupa espacio.
     *
     * @param  array<string, mixed>|null  $r
     * @return array{stamp: string, at: string|null}|null
     */
    private function restored(?array $r): ?array
    {
        if (($r['state'] ?? null) !== 'restored' || ! is_string($r['stamp'] ?? null) || preg_match('/^\d{8}T\d{6}Z$/D', $r['stamp']) !== 1) {
            return null;
        }

        return ['stamp' => $r['stamp'], 'at' => $this->str($r['at'] ?? null)];
    }

    /** @return array<string, mixed>|null */
    private function lastTest(mixed $t): ?array
    {
        if (! is_array($t)) {
            return null;
        }

        return [
            'ok' => (bool) ($t['ok'] ?? false),
            'code' => $this->str($t['code'] ?? null),
            'message' => $this->str($t['message'] ?? null),
            'at' => $this->str($t['at'] ?? null),
            'free_bytes' => is_int($t['free_bytes'] ?? null) ? $t['free_bytes'] : null,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $j
     * @return array<string, mixed>|null
     */
    private function job(?array $j): ?array
    {
        if ($j === null) {
            return null;
        }
        $last = is_array($j['last_success'] ?? null) ? $j['last_success'] : null;

        return [
            'state' => in_array($j['state'] ?? null, ['queued', 'running', 'succeeded', 'failed'], true) ? $j['state'] : null,
            'started_at' => $this->str($j['started_at'] ?? null),
            'finished_at' => $this->str($j['finished_at'] ?? null),
            'name' => $this->str($j['name'] ?? null),
            'size_bytes' => is_int($j['size_bytes'] ?? null) ? $j['size_bytes'] : null,
            'code' => $this->str($j['code'] ?? null),
            'message' => $this->str($j['message'] ?? null),
            'last_success' => $last === null ? null : [
                'finished_at' => $this->str($last['finished_at'] ?? null),
                'name' => $this->str($last['name'] ?? null),
                'size_bytes' => is_int($last['size_bytes'] ?? null) ? $last['size_bytes'] : null,
            ],
        ];
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, string|null>|null
     */
    private function pick(mixed $value, array $keys): ?array
    {
        if (! is_array($value)) {
            return null;
        }
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = $this->str($value[$key] ?? null);
        }

        return $out;
    }

    private function str(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? mb_substr($value, 0, 2000) : null;
    }
}
