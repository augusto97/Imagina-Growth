<?php

declare(strict_types=1);

namespace App\Domain\Sites\Models;

use App\Domain\Commerce\Models\ProductFeed;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;

/**
 * Una web conectada (modelo-de-datos.md §1): con el plugin de WordPress o, desde la 0.95.0, con una línea de código. Qué puede cada una lo
 * dice `SiteCapabilities` (`can`, `whereCan`): nadie mira `platform` ni `install` por su cuenta.
 *
 * @property string $id
 * @property int $ch_id
 * @property string $workspace_id
 * @property string $platform woocommerce, wordpress o una de `SiteCapabilities::SCRIPT_PLATFORMS`
 * @property string $install plugin o script
 * @property string|null $name
 * @property string $url
 * @property string $host
 * @property string|null $rest_url
 * @property list<string>|null $domains
 * @property string $public_key
 * @property string|null $secret vacía si se conectó con la línea de código: ahí nada se firma
 * @property string|null $previous_secret
 * @property Carbon|null $previous_secret_expires_at
 * @property string|null $pending_secret
 * @property Carbon|null $pending_secret_at
 * @property string $status
 * @property string|null $timezone
 * @property string|null $currency
 * @property array<string, mixed>|null $capabilities
 * @property array<string, mixed>|null $settings
 * @property array<string, mixed>|null $backfill_state
 * @property array<string, mixed>|null $health
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $address_seen_at
 * @property array{from: string, url: string, rest_url: string|null, reason: string, at: string}|null $address_auto
 * @property Carbon|null $last_event_at
 * @property Carbon|null $script_seen_at la última vez que la línea de código funcionó en una visita; si solo se vio escrita en la página, `WebInstall`
 * @property Carbon|null $connected_at
 * @property Carbon|null $removed_at
 * @property string|null $sales_excluded
 * @property array<string, mixed>|null $alerts
 */
class Site extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'st';

    public const STATUS_PENDING = 'pending';

    public const STATUS_CONNECTED = 'connected';

    public const STATUS_DEGRADED = 'degraded';

    public const STATUS_DISCONNECTED = 'disconnected';

    protected $fillable = [
        'workspace_id', 'platform', 'install', 'name', 'url', 'host', 'rest_url', 'domains', 'public_key', 'secret',
        'secret_rotated_at', 'previous_secret', 'previous_secret_expires_at', 'pending_secret', 'pending_secret_at',
        'status', 'timezone', 'currency',
        'plugin_version', 'wp_version', 'wc_version', 'php_version', 'capabilities', 'settings',
        'backfill_state', 'health', 'connected_at', 'last_seen_at', 'last_event_at', 'script_seen_at', 'tracking_domain',
    ];

    protected $attributes = ['install' => SiteCapabilities::PLUGIN];

    protected $hidden = ['secret', 'previous_secret', 'pending_secret'];

    protected function casts(): array
    {
        return [
            'ch_id' => 'integer',
            'domains' => 'array',
            'secret' => 'encrypted',
            'previous_secret' => 'encrypted',
            'pending_secret' => 'encrypted',
            'pending_secret_at' => 'datetime',
            'capabilities' => 'array',
            'settings' => 'array',
            'backfill_state' => 'array',
            'health' => 'array',
            'secret_rotated_at' => 'datetime',
            'previous_secret_expires_at' => 'datetime',
            'connected_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'address_seen_at' => 'datetime',
            'address_auto' => 'array',
            'last_event_at' => 'datetime',
            'script_seen_at' => 'datetime',
            'removed_at' => 'datetime',
            'sales_excluded_at' => 'datetime',
            'alerts' => 'array',
        ];
    }

    /**
     * Los que se muestran en las listas: sin los que alguien eliminó (0.79.0).
     *
     * @param  Builder<self>  $query
     */
    public function scopeListed(Builder $query): void
    {
        $query->whereNull('removed_at');
    }

    /**
     * El que responde por el negocio cuando nadie elige uno (0.84.0): la tienda, aunque la página corporativa se haya conectado antes;
     * sin tienda, el primero conectado. A la página que no vende no se le pide un cupón, el costo del envío ni un enlace de pago.
     *
     * Después de la que nos manda sus pedidos va la que tiene sus productos en un archivo (0.95.0), aunque esté hecha a la medida o todavía le falte la
     * línea de código: el agente ya le vende por WhatsApp.
     *
     * @param  Builder<self>  $query
     */
    public function scopeMainSite(Builder $query): void
    {
        $file = fn (QueryBuilder $q) => $q->selectRaw('1')->from('product_feeds')->whereColumn('product_feeds.site_id', 'sites.id')->where('product_feeds.status', ProductFeed::ACTIVE);
        $query->where(fn (Builder $q) => $q->whereIn('status', [self::STATUS_CONNECTED, self::STATUS_DEGRADED])
            ->orWhere(fn (Builder $w) => $w->where('status', self::STATUS_PENDING)->whereNull('removed_at')->whereExists($file)))
            ->orderByRaw('case when install = ? and platform = ? then 0 when exists (select 1 from product_feeds where product_feeds.site_id = sites.id and product_feeds.status = ?) then 1 else 2 end',
                [SiteCapabilities::PLUGIN, 'woocommerce', ProductFeed::ACTIVE])
            ->storeFirst();
    }

    /**
     * La tienda antes que las demás y, entre iguales, la más antigua. Entre las tiendas, primero la que nos manda sus pedidos (0.95.0): Shopify o Tiendanube
     * con la línea de código venden, y por eso van antes que una página, pero un cupón o un carrito solo se pueden crear en la otra.
     *
     * @param  Builder<self>  $query
     */
    public function scopeStoreFirst(Builder $query): void
    {
        SiteCapabilities::storeFirst($query);
        $query->orderBy('created_at');
    }

    /** ¿Puede eso? Lo dice `SiteCapabilities`, con una de sus constantes (0.95.0). */
    public function can(string $what): bool
    {
        return SiteCapabilities::can($this, $what);
    }

    /**
     * Las que pueden eso.
     *
     * @param  Builder<self>  $query
     */
    public function scopeWhereCan(Builder $query, string $what): void
    {
        SiteCapabilities::only($query, $what);
    }

    /**
     * Secretos válidos para verificar una firma: el actual y, durante 24 h
     * después de rotar, el anterior (api-connector.md §2). Ninguno si se conectó con la línea de código (0.95.0): ahí nada se firma,
     * aunque haya quedado una clave de cuando tenía el plugin.
     *
     * @return list<string>
     */
    public function verificationSecrets(): array
    {
        if ($this->secret === null || ! $this->can(SiteCapabilities::COMMANDS)) {
            return [];
        }
        $secrets = [$this->secret];
        if ($this->previous_secret !== null && $this->previous_secret_expires_at?->isFuture()) {
            $secrets[] = $this->previous_secret;
        }
        // Una rotación sin respuesta del sitio (0.67.0, G3): el sitio pudo haberla aplicado y ya firmar con la nueva.
        if ($this->pending_secret !== null) {
            $secrets[] = $this->pending_secret;
        }

        return $secrets;
    }

    /**
     * Ajustes efectivos: los del sitio sobre los valores por defecto.
     *
     * @return array<string, mixed>
     */
    public function effectiveSettings(): array
    {
        /** @var array<string, mixed> $defaults */
        $defaults = config('igr.site_defaults');

        return array_replace($defaults, $this->settings ?? []);
    }

    public function isActive(): bool
    {
        return in_array($this->status, [self::STATUS_CONNECTED, self::STATUS_DEGRADED], true);
    }

    /**
     * ¿Se le contesta a quien visita la web? A la conectada y también a la que se acaba de crear con la línea de código (0.95.0): mientras nadie la
     * vea funcionar está `pending`, y es su primera visita la que la conecta (`SeeWebLine`).
     */
    public function answers(): bool
    {
        return $this->isActive() || ($this->install === SiteCapabilities::SCRIPT && $this->status === self::STATUS_PENDING && $this->removed_at === null);
    }

    /**
     * Las que contestan, como `answers()`.
     *
     * @param  Builder<self>  $query
     */
    public function scopeAnswering(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->whereIn('status', [self::STATUS_CONNECTED, self::STATUS_DEGRADED])
            ->orWhere(fn (Builder $q) => $q->where('install', SiteCapabilities::SCRIPT)->where('status', self::STATUS_PENDING)->whereNull('removed_at')));
    }

    public function commandsUrl(): ?string
    {
        return $this->rest_url ? rtrim($this->rest_url, '/').'/commands' : null;
    }
}
