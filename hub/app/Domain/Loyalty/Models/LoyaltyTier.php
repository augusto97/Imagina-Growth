<?php

declare(strict_types=1);

namespace App\Domain\Loyalty\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * Nivel VIP. `rank` más alto = mejor nivel. El contacto queda en el nivel más
 * alto cuyo umbral (gasto, puntos o pedidos en 12 meses) alcanza.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $program_id
 * @property string $name
 * @property int $rank
 * @property string $threshold_type
 * @property string $threshold
 * @property array<string, mixed>|null $benefits
 * @property string|null $wc_role
 */
class LoyaltyTier extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'tr';

    public const THRESHOLD_TYPES = ['spend_12m', 'points_12m', 'orders_12m'];

    protected $fillable = ['workspace_id', 'program_id', 'name', 'rank', 'threshold_type', 'threshold', 'benefits', 'wc_role'];

    protected function casts(): array
    {
        return ['benefits' => 'array', 'rank' => 'integer', 'threshold' => 'decimal:2'];
    }

    /** Promete envío gratis, lo dé ya la tienda en el pago o todavía no. */
    public function promisesFreeShipping(): bool
    {
        return (bool) ($this->benefits['free_shipping'] ?? false);
    }

    /**
     * Alguien del negocio aceptó que la tienda dé ese envío gratis en el pago, que es quien lo asume (0.78.0). Los
     * niveles guardados antes no lo tienen: siguen como estaban hasta que lo confirmen (`SaveLoyaltyProgram::resolveFreeShipping`).
     */
    public function givesFreeShipping(): bool
    {
        return $this->promisesFreeShipping() && (bool) ($this->benefits['free_shipping_confirmed'] ?? false);
    }

    public function multiplier(): float
    {
        $m = (float) ($this->benefits['multiplier'] ?? 1);

        return $m >= 1 && $m <= 10 ? $m : 1.0;
    }
}
