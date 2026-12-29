<?php

declare(strict_types=1);

namespace App\Domain\Billing\Models;

use App\Domain\Billing\Plans\PlanCatalog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Plan de la plataforma (M21). La clave es legible (`tienda_crece`); los datos vienen
 * de `config/igr-plans.php` con `igr:plans:sync`. No pertenece a un espacio de trabajo.
 *
 * @property string $id
 * @property string $name
 * @property string $metric orders | contacts | either (pedidos con una tienda conectada; si no, contactos activos)
 * @property int $included pedidos o contactos al mes; con `either`, los pedidos
 * @property int|null $included_contacts con `either`, los contactos activos al mes de un negocio sin tienda
 * @property list<string> $modules
 * @property array<string, int|float>|null $limits
 * @property string $price_usd
 * @property string|null $price_cop
 * @property int|null $clients_included plan de agencia: cuántos clientes van en el precio, además del negocio de la agencia (null: el precio es por negocio)
 * @property string|null $extra_client_usd lo que paga cada cliente después de los incluidos
 * @property string|null $extra_client_cop
 * @property bool $plus_tax sus precios se muestran con «+ IVA» (0.98.0); se cobra el precio tal cual
 * @property bool $ai_by_consumption la IA con la clave de la plataforma se factura aparte, por lo que se gastó
 * @property bool $public
 * @property Carbon|null $archived_at
 */
class Plan extends Model
{
    public const ORDERS = 'orders';

    public const CONTACTS = 'contacts';

    /** Lo que corresponda al negocio (0.72.0): `PlanResolver::metric`. */
    public const EITHER = 'either';

    public const METRICS = [self::ORDERS, self::CONTACTS, self::EITHER];

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'name', 'metric', 'included', 'included_contacts', 'modules', 'limits', 'price_usd', 'price_cop',
        'clients_included', 'extra_client_usd', 'extra_client_cop', 'ai_by_consumption', 'plus_tax', 'public', 'archived_at'];

    protected function casts(): array
    {
        return ['modules' => 'array', 'limits' => 'array', 'included' => 'integer', 'included_contacts' => 'integer', 'public' => 'boolean',
            'price_usd' => 'decimal:2', 'price_cop' => 'decimal:2', 'clients_included' => 'integer', 'extra_client_usd' => 'decimal:2', 'extra_client_cop' => 'decimal:2',
            'ai_by_consumption' => 'boolean', 'plus_tax' => 'boolean', 'archived_at' => 'datetime'];
    }

    /**
     * Los planes que se le ofrecen a un cliente: públicos, vigentes y, si no es una agencia, sin los de agencia.
     *
     * @param  Builder<Plan>  $query
     */
    public function scopeOffered(Builder $query, bool $agency = false): void
    {
        // «Sin plan» no se ofrece aunque alguien lo marque como público (0.98.0).
        $query->where('public', true)->whereNull('archived_at')->when(! $agency, fn ($q) => $q->whereNull('clients_included'))
            ->when(PlanCatalog::noPlanId(), fn ($q, string $none) => $q->whereKeyNot($none));
    }

    /** ¿Se puede comparar o pasar de uno al otro? Lo mismo que miden, o cualquiera si uno sirve para todos. */
    public static function comparable(?string $from, string $to): bool
    {
        return $from === null || $from === '' || $from === $to || $from === self::EITHER || $to === self::EITHER;
    }

    /** @return array<string, mixed> */
    public function toPublicArray(): array
    {
        return [
            'id' => $this->id, 'name' => $this->name, 'metric' => $this->metric, 'included' => $this->included,
            'included_contacts' => $this->included_contacts,
            'modules' => array_values((array) $this->modules), 'limits' => (array) ($this->limits ?? []),
            'price_usd' => (string) $this->price_usd, 'price_cop' => $this->price_cop !== null ? (string) $this->price_cop : null,
            'clients_included' => $this->clients_included,
            'extra_client_usd' => $this->extra_client_usd !== null ? (string) $this->extra_client_usd : null,
            'extra_client_cop' => $this->extra_client_cop !== null ? (string) $this->extra_client_cop : null,
            'ai_by_consumption' => (bool) $this->ai_by_consumption,
            // El gratuito no tiene precio que lo lleve.
            'plus_tax' => $this->plus_tax && (float) $this->price_usd > 0,
            'archived' => $this->archived_at !== null,
        ];
    }
}
