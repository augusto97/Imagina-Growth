<?php

declare(strict_types=1);

namespace App\Domain\ImaginaBase\Actions;

use App\Domain\ImaginaBase\Models\BaseConnection;
use App\Domain\ImaginaBase\Support\BaseApiException;
use App\Domain\ImaginaBase\Support\BaseClient;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Net\SafeUrl;
use Illuminate\Validation\ValidationException;

/**
 * Conectar Imagina Base con la llave que pegó el dueño (0.64.0): `GET /whoami` la prueba y dice de qué empresa es y
 * con qué permiso. Se guarda cifrada; de ella solo se muestran los últimos 4 caracteres. Volver a conectar con otra
 * llave conserva lo que ya se sincronizaba (si es la misma empresa) y vuelve a registrar el aviso.
 */
final class ConnectBase
{
    public function __construct(private readonly EnsureBaseWebhook $webhook, private readonly RecordAuditLog $audit) {}

    public function handle(Workspace $workspace, string $token, ?string $baseUrl, ?string $userId): BaseConnection
    {
        $token = trim($token);
        if (preg_match('/\Aib_pat_[A-Za-z0-9_\-]{16,200}\z/', $token) !== 1) {
            throw ValidationException::withMessages(['token' => __('La llave de Imagina Base empieza por ib_pat_. Cópiala completa desde Base → Ajustes → API.')]);
        }
        $baseUrl = rtrim(trim((string) ($baseUrl ?: config('igr.imagina_base.url'))), '/');
        if (($problem = SafeUrl::problem($baseUrl)) !== null || parse_url($baseUrl, PHP_URL_PATH) !== null && parse_url($baseUrl, PHP_URL_PATH) !== '') {
            throw ValidationException::withMessages(['base_url' => $problem ?? __('Escribe solo la dirección de Imagina Base, sin rutas.')]);
        }
        try {
            $who = (new BaseClient($baseUrl.'/api/v1', $token))->whoami();
        } catch (BaseApiException $e) {
            throw ValidationException::withMessages(['token' => $e->words()]);
        }
        $tenant = is_array($who['tenant'] ?? null) ? $who['tenant'] : [];
        $user = is_array($who['user'] ?? null) ? $who['user'] : [];
        $scope = (string) (($who['token'] ?? [])['scope'] ?? 'full');
        if ($scope === 'read') {
            throw ValidationException::withMessages(['token' => __('Esa llave es solo de lectura. Crea una con permiso «Leer y escribir» para poder escribir en tus listas.')]);
        }

        $connection = BaseConnection::query()->first();
        $sameTenant = $connection !== null && $connection->tenant_id === (string) ($tenant['id'] ?? '');
        if ($connection !== null && ! $sameTenant) {
            app(DisconnectBase::class)->handle($connection, $userId, audit: false);
            $connection = null;
        }
        $attributes = [
            'base_url' => $baseUrl,
            'token_hint' => substr($token, -4),
            'token_scope' => $scope,
            'tenant_id' => (string) ($tenant['id'] ?? ''),
            'tenant_name' => mb_substr((string) ($tenant['name'] ?? ''), 0, 190),
            'connected_as' => mb_substr((string) ($user['name'] ?? ''), 0, 190),
            'status' => 'active',
            'last_error' => null,
        ];
        if ($connection === null) {
            $connection = BaseConnection::query()->create($attributes + ['workspace_id' => $workspace->id, 'config' => ['token' => $token], 'created_by' => $userId]);
        } else {
            $connection->forceFill($attributes + ['config' => array_merge($connection->config, ['token' => $token])])->save();
        }
        $this->webhook->handle($connection);
        $this->audit->handle('imagina_base.connected', $connection, ['tenant' => $connection->tenant_name, 'scope' => $scope], $workspace->id, userId: $userId);

        return $connection->refresh();
    }
}
