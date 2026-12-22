<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Models;

use App\Domain\Connections\Support\UsesOAuthConnection;
use App\Domain\Measurement\Enums\DestinationMode;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Support\DestinationEvents;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Destino de conversiones (modelo-de-datos.md §7). `config` va cifrado: tokens,
 * dataset/pixel, cuentas y acciones de conversión. `pixel_id` es público.
 *
 * Con `oauth_connection_id` (Conexiones con un clic, §16) los tokens salen de la
 * conexión: Meta y TikTok en `credential()`, Google en GoogleAccessToken. Los
 * tokens pegados a mano siguen funcionando y son el respaldo si la conexión se cierra.
 *
 * @property string $id
 * @property string $workspace_id
 * @property Platform $platform
 * @property string|null $name
 * @property array<string, mixed> $config
 * @property string|null $oauth_connection_id
 * @property list<string>|null $events_enabled
 * @property DestinationMode $mode
 * @property string|null $pixel_id
 * @property string|null $test_event_code
 * @property string $status
 * @property string|null $last_error
 * @property CarbonInterface|null $last_delivered_at
 * @property array<string, array{delivered_at?: string|null, error?: string|null, error_at?: string|null}>|null $deliveries
 * @property string|null $spend_account
 * @property CarbonImmutable|null $spend_from
 * @property CarbonImmutable|null $spend_through
 * @property CarbonInterface|null $spend_tried_at
 * @property CarbonInterface|null $spend_filled_at
 * @property string|null $spend_error
 */
class AdDestination extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid, UsesOAuthConnection;

    public const ID_PREFIX = 'dst';

    /** Claves de `config` que la conexión reemplaza (Meta y TikTok: el token de CAPI/Events y el de anuncios). */
    private const CONNECTION_TOKENS = ['access_token', 'ads_access_token'];

    protected $fillable = ['workspace_id', 'platform', 'name', 'config', 'oauth_connection_id', 'events_enabled', 'mode', 'pixel_id', 'test_event_code', 'status', 'last_error', 'last_delivered_at'];

    protected $hidden = ['config'];

    protected static function booted(): void
    {
        // Lo que envía cada espacio de trabajo cambia al crear, borrar o cambiar el estado o los eventos (0.42.0).
        static::saved(function (AdDestination $d): void {
            if ($d->wasRecentlyCreated || $d->wasChanged(['status', 'events_enabled', 'workspace_id'])) {
                DestinationEvents::forget($d->workspace_id);
            }
        });
        static::deleted(fn (AdDestination $d) => DestinationEvents::forget($d->workspace_id));
    }

    protected function casts(): array
    {
        return [
            'platform' => Platform::class,
            'mode' => DestinationMode::class,
            'config' => 'encrypted:array',
            'events_enabled' => 'array',
            'last_delivered_at' => 'datetime',
            // Cada envío (Analytics, Google Ads…) con su última entrega y su error (0.77.0).
            'deliveries' => 'array',
            // Los días de gasto que ya hay, sin huecos (0.75.0, SpendHistory).
            'spend_from' => 'immutable_date',
            'spend_through' => 'immutable_date',
            'spend_tried_at' => 'datetime',
            'spend_filled_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /**
     * El píxel que carga el sitio por plataforma (modo «completo», `/v1/s/config`): si dos lo piden, el del último.
     *
     * @param  iterable<self>  $active  los destinos activos, por ID
     * @return array<string, string>
     */
    public static function sitePixels(iterable $active): array
    {
        $pixels = [];
        foreach ($active as $destination) {
            if ($destination->mode === DestinationMode::Full && $destination->pixel_id !== null) {
                $pixels[$destination->platform->value] = $destination->pixel_id;
            }
        }

        return $pixels;
    }

    /** ¿Este destino envía el evento del catálogo de Imagina Growth? */
    public function sends(string $event): bool
    {
        /** @var array<string, array<string, mixed>> $map */
        $map = config('igr-measurement.events');
        if (! isset($map[$event])) {
            return false;
        }
        if ($this->events_enabled === null) {
            return (bool) ($map[$event]['default'] ?? false);
        }

        return in_array($event, $this->events_enabled, true);
    }

    /**
     * Anota cómo le fue a un envío (`$error` null: llegó) sin tocar los demás (0.77.0). Con la fila tomada, porque
     * Analytics y Google Ads entregan a la vez. `last_error` queda con lo que siga fallando de cualquiera.
     */
    public function recordDelivery(string $target, ?string $error): void
    {
        DB::transaction(function () use ($target, $error): void {
            $row = self::query()->lockForUpdate()->find($this->id);
            if ($row === null) {
                return;
            }
            $now = now()->toIso8601String();
            $row->deliveries = array_replace($row->deliveries ?? [], [$target => $error === null
                ? ['delivered_at' => $now, 'error' => null, 'error_at' => null]
                : ['delivered_at' => $row->deliveries[$target]['delivered_at'] ?? null, 'error' => $error, 'error_at' => $now]]);
            $row->last_error = $row->deliveryError() ?? $row->spend_error;
            if ($error === null) {
                $row->last_delivered_at = now();
            }
            $row->save();
        });
    }

    /** El error de algún envío que sigue sin arreglarse, o null. */
    public function deliveryError(): ?string
    {
        foreach ($this->deliveries ?? [] as $delivery) {
            if (($delivery['error'] ?? null) !== null) {
                return $delivery['error'];
            }
        }

        return null;
    }

    /** Al volver a conectar o a elegir las cuentas se empieza sin errores; lo que ya llegó se conserva. */
    public function forgetErrors(): static
    {
        return $this->forceFill([
            'last_error' => null,
            'spend_error' => null,
            'deliveries' => $this->deliveries === null ? null : array_map(fn (array $d) => ['delivered_at' => $d['delivered_at'] ?? null, 'error' => null, 'error_at' => null], $this->deliveries),
        ]);
    }

    public function credential(string $key): ?string
    {
        if ($this->platform !== Platform::Google && in_array($key, self::CONNECTION_TOKENS, true) && ($token = $this->connectionToken()) !== null) {
            return $token;
        }
        $value = $this->config[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * ¿Hay acceso de Google (OAuth) para Data Manager o Google Ads? Con la conexión de la plataforma revisa el
     * alcance concedido (`datamanager` o `adwords`); a mano, el refresh token pegado. No llama a Google.
     */
    public function hasGoogleAuth(string $scope = 'https://www.googleapis.com/auth/datamanager'): bool
    {
        $connection = $this->linkedConnection();
        if ($connection !== null && $connection->isActive() && $connection->hasScope($scope)) {
            return true;
        }

        return $this->credential('oauth_refresh_token') !== null;
    }
}
