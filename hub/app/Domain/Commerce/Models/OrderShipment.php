<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * La guía de un pedido y en qué va (0.49.0, `Commerce\Shipping\RecordShipment`).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $site_id
 * @property string|null $order_id
 * @property string|null $order_external_id
 * @property string|null $order_number
 * @property string|null $contact_id
 * @property string|null $carrier
 * @property string|null $tracking_number
 * @property string|null $tracking_key
 * @property string|null $tracking_url
 * @property string $status created | shipped | in_transit | out_for_delivery | delivered | exception | returned | canceled
 * @property string|null $status_detail
 * @property string $source store | status
 * @property list<array{status: string, detail: string|null, at: string, source: string}>|null $events
 * @property array<string, string>|null $notified
 * @property CarbonInterface|null $last_event_at
 * @property CarbonInterface|null $shipped_at
 * @property CarbonInterface|null $delivered_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Order|null $order
 */
class OrderShipment extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'shp';

    protected $fillable = [
        'workspace_id', 'site_id', 'order_id', 'order_external_id', 'order_number', 'contact_id', 'carrier',
        'tracking_number', 'tracking_key', 'tracking_url', 'status', 'status_detail', 'source',
        'events', 'notified', 'last_event_at', 'shipped_at', 'delivered_at',
    ];

    protected function casts(): array
    {
        return [
            'events' => 'encrypted:array',
            'notified' => 'array',
            'last_event_at' => 'datetime',
            'shipped_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** El número de guía para buscar: en mayúsculas y sin espacios. */
    public static function keyOf(?string $number): ?string
    {
        $key = strtoupper((string) preg_replace('/\s+/', '', (string) $number));

        return $key !== '' ? substr($key, 0, 100) : null;
    }
}
