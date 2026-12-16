<?php

declare(strict_types=1);

namespace App\Domain\ImaginaBase\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * La cuenta de Imagina Base del negocio (0.64.0, modulos.md M19), una por negocio. `config` va cifrado (`token`, el
 * `ib_pat_…` que pegó el dueño, y `webhook_secret`, el que Base devuelve una sola vez al crear el aviso) y nunca sale en
 * la API.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $base_url
 * @property array<string, mixed> $config
 * @property string|null $token_hint
 * @property string|null $token_scope read | full
 * @property string|null $tenant_id
 * @property string|null $tenant_name
 * @property string|null $connected_as
 * @property string|null $webhook_id
 * @property string|null $webhook_status active | unavailable | failed | null (sin aviso: nada vuelve de Base)
 * @property string $status active | error
 * @property string|null $last_error
 * @property CarbonInterface|null $last_event_at
 * @property string|null $created_by
 * @property CarbonInterface|null $created_at
 */
class BaseConnection extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'ibc';

    protected $fillable = ['workspace_id', 'base_url', 'config', 'token_hint', 'token_scope', 'tenant_id', 'tenant_name', 'connected_as', 'webhook_id', 'webhook_status', 'status', 'last_error', 'last_event_at', 'created_by'];

    protected $hidden = ['config'];

    protected function casts(): array
    {
        return [
            'config' => 'encrypted:array',
            'last_event_at' => 'datetime',
        ];
    }

    /** @return HasMany<BaseSync, $this> */
    public function syncs(): HasMany
    {
        return $this->hasMany(BaseSync::class, 'connection_id');
    }

    public function token(): string
    {
        return (string) ($this->config['token'] ?? '');
    }

    public function webhookSecret(): ?string
    {
        $secret = $this->config['webhook_secret'] ?? null;

        return is_string($secret) && $secret !== '' ? $secret : null;
    }

    /** La raíz de la API: `https://base.imagina.cloud/api/v1`. */
    public function apiUrl(): string
    {
        return rtrim($this->base_url, '/').'/api/v1';
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function canWrite(): bool
    {
        return $this->token_scope !== 'read';
    }
}
