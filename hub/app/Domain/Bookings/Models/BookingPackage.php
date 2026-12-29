<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Un paquete de sesiones que vende el negocio (0.83.0, docs/diseno/paquetes-sesiones.md §2): «10 clases de yoga». Solo es lo que se
 * vende de aquí en adelante: lo ya vendido vive en `PackagePurchase`, con su copia.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property list<string> $service_ids ULID de los servicios que descuentan una sesión
 * @property int $sessions
 * @property string $price en la moneda del negocio
 * @property bool $plus_tax su precio se muestra con «+ IVA» (0.98.0); se cobra el precio tal cual
 * @property int|null $valid_days días que dura desde la compra; null: no vence
 * @property int|null $return_hours con cuánta anticipación cancela para recuperar la sesión; null: no la recupera
 * @property bool $book_after_expiry si una cita puede quedar después del vencimiento
 * @property bool $on_page
 * @property bool $on_chat
 * @property string|null $offer_when cuándo ofrecerlo, lo lee el agente
 * @property bool $active false: en pausa, no se vende
 * @property CarbonInterface|null $archived_at
 * @property CarbonInterface|null $created_at
 */
class BookingPackage extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'pkg';

    /** Mínimo y máximo de sesiones. */
    public const SESSIONS = [2, 200];

    /** Los días de duración que se pueden elegir; null, no vence. */
    public const VALID_DAYS = [30, 60, 90, 180, 365];

    /** Cuántos puede tener un negocio sin archivar. */
    public const MAX = 50;

    /** Lo mismo que la base: uno recién creado ya trae sus reglas sin volver a leerlo. */
    protected $attributes = ['book_after_expiry' => false, 'on_page' => true, 'on_chat' => true, 'active' => true, 'plus_tax' => false];

    protected $fillable = ['workspace_id', 'name', 'service_ids', 'sessions', 'price', 'valid_days', 'return_hours', 'book_after_expiry', 'on_page', 'on_chat',
        'offer_when', 'active', 'archived_at', 'plus_tax'];

    protected function casts(): array
    {
        return ['service_ids' => 'array', 'sessions' => 'integer', 'price' => 'decimal:2', 'valid_days' => 'integer', 'return_hours' => 'integer',
            'book_after_expiry' => 'boolean', 'on_page' => 'boolean', 'on_chat' => 'boolean', 'active' => 'boolean', 'plus_tax' => 'boolean', 'archived_at' => 'datetime'];
    }

    /** Se está vendiendo: ni en pausa ni archivado. */
    public function isOnSale(): bool
    {
        return $this->active && $this->archived_at === null;
    }

    /**
     * @param  Builder<BookingPackage>  $query
     */
    public function scopeOnSale(Builder $query): void
    {
        $query->where('active', true)->whereNull('archived_at');
    }
}
