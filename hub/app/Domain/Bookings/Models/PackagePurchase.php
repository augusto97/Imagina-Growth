<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Un paquete que compró una persona (0.83.0, docs/diseno/paquetes-sesiones.md §6), con su copia de lo que compró: cambiar o archivar
 * el paquete no la toca.
 *
 * `remaining` y `status` los escribe solo `PackageLedger` (dentro del candado de la compra y junto a su movimiento). Nadie más
 * suma ni resta sesiones; las cifras para mostrar las da `PackagePresenter`.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $package_id
 * @property string $contact_id
 * @property string|null $payment_link_id su cobro; null si se registró sin contar como venta
 * @property string $name
 * @property list<string> $service_ids ULID de los servicios que cubre
 * @property int $sessions las que compró
 * @property string $price lo que se le cobró
 * @property string $currency
 * @property int|null $valid_days
 * @property int|null $return_hours
 * @property bool $book_after_expiry
 * @property int $remaining las disponibles
 * @property string $status pending | active | used | expired | refunded
 * @property bool $counts si suma como venta
 * @property string $via inbox | booking | api | ai (quién lo vendió, como en `payment_links.created_via`)
 * @property string|null $method cómo pagó si se registró a mano
 * @property string|null $note cifrada
 * @property CarbonInterface|null $paid_at desde cuándo lo tiene
 * @property CarbonInterface|null $expires_at el final del día en que vence, en la zona del negocio
 * @property int|null $expiring_mark el último aviso de «por vencer» que salió
 * @property string|null $refunded_amount
 * @property CarbonInterface|null $refunded_at
 * @property string|null $created_by
 * @property string|null $client_id
 * @property CarbonInterface|null $created_at
 */
class PackagePurchase extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'pku';

    public const STATUSES = ['pending', 'active', 'used', 'expired', 'refunded'];

    protected $attributes = ['remaining' => 0, 'status' => 'pending', 'counts' => true, 'book_after_expiry' => false];

    protected $fillable = ['workspace_id', 'package_id', 'contact_id', 'payment_link_id', 'name', 'service_ids', 'sessions', 'price', 'currency', 'valid_days',
        'return_hours', 'book_after_expiry', 'counts', 'via', 'method', 'note', 'created_by', 'client_id'];

    protected $hidden = ['note'];

    protected function casts(): array
    {
        return ['service_ids' => 'array', 'sessions' => 'integer', 'price' => 'decimal:2', 'valid_days' => 'integer', 'return_hours' => 'integer',
            'book_after_expiry' => 'boolean', 'remaining' => 'integer', 'counts' => 'boolean', 'note' => 'encrypted', 'paid_at' => 'datetime', 'expires_at' => 'datetime',
            'expiring_mark' => 'integer', 'refunded_amount' => 'decimal:2', 'refunded_at' => 'datetime'];
    }

    /**
     * Las que se pueden usar hoy, primero la que vence antes: si alguien tiene dos, así no pierde la que está por vencer.
     *
     * @param  Builder<PackagePurchase>  $query
     */
    public function scopeUsable(Builder $query): void
    {
        $query->where('status', 'active')->where('remaining', '>', 0)->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderByRaw('expires_at IS NULL')->orderBy('expires_at')->orderBy('paid_at')->orderBy('id');
    }

    /**
     * ¿La empezó alguien que escribió los datos en la página de reservas? No prueba que sea esa persona: su enlace de pago no se le da
     * a nadie más y su página no cuenta nada de ella. Quien entra con su enlace personal no lleva `client_id`.
     */
    public function typed(): bool
    {
        return $this->via === 'booking' && $this->created_by === null && $this->client_id !== null;
    }

    public function covers(string $serviceId): bool
    {
        return in_array($serviceId, $this->service_ids, true);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && ! $this->expires_at->isFuture();
    }

    /** ¿Una cita puede quedar a esa hora? Después del vencimiento, solo si el negocio lo dejó. */
    public function allowsAt(CarbonInterface $start): bool
    {
        return $this->book_after_expiry || $this->expires_at === null || $start->lessThanOrEqualTo($this->expires_at);
    }

    /** Hasta cuándo puede quedar una cita con este paquete; null, sin límite. */
    public function bookableUntil(): ?CarbonImmutable
    {
        return $this->book_after_expiry || $this->expires_at === null ? null : CarbonImmutable::instance($this->expires_at);
    }
}
