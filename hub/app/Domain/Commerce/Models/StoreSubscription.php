<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Una suscripción de la tienda (WooCommerce Subscriptions) como está hoy (0.93.0, `Commerce\Projectors\SubscriptionProjector`).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $site_id
 * @property string $external_id
 * @property string|null $contact_id
 * @property string $status el de WooCommerce: active, on-hold (en pausa o sin pagar), pending-cancel, cancelled, expired…
 * @property CarbonInterface|null $next_payment_at
 * @property CarbonInterface|null $dated_at desde cuándo se sabe esa fecha
 * @property string|null $total
 * @property string|null $currency
 * @property string|null $billing_period day, week, month o year
 * @property CarbonInterface|null $reminded_at la última vez que una automatización le recordó este cobro
 * @property CarbonInterface $as_of de cuándo es lo que dice esta fila
 */
class StoreSubscription extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'ssu';

    protected $fillable = ['workspace_id', 'site_id', 'external_id', 'contact_id', 'status', 'next_payment_at', 'dated_at', 'total', 'currency', 'billing_period', 'as_of'];

    protected function casts(): array
    {
        return ['next_payment_at' => 'datetime', 'dated_at' => 'datetime', 'reminded_at' => 'datetime', 'as_of' => 'datetime'];
    }
}
