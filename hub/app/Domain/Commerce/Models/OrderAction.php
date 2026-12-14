<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Algo que se pide hacer con un pedido desde el chat y que el cliente confirma con un botón (0.48.0,
 * `Commerce\Support\OrderActions`): cancelarlo, cambiar la dirección de envío o pasar la contraentrega a pago anticipado.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $order_id
 * @property string|null $contact_id
 * @property string|null $conversation_id
 * @property string $kind cancel | address | prepay
 * @property string $status asked | link_sent | done | paid | reverted | declined | expired | failed | withdrawn
 * @property string $requested_by usr_… | ai | auto
 * @property array<string, mixed>|null $payload cifrado: la dirección nueva o el descuento; se borra al terminar
 * @property string|null $total
 * @property string|null $discount
 * @property string|null $currency
 * @property string|null $message_id
 * @property string|null $reason
 * @property CarbonInterface|null $expires_at
 * @property CarbonInterface|null $answered_at
 * @property CarbonInterface|null $done_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class OrderAction extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'oac';

    protected $fillable = [
        'workspace_id', 'order_id', 'contact_id', 'conversation_id', 'kind', 'status', 'requested_by', 'payload',
        'total', 'discount', 'currency', 'message_id', 'reason', 'expires_at', 'answered_at', 'done_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array',
            'expires_at' => 'datetime',
            'answered_at' => 'datetime',
            'done_at' => 'datetime',
        ];
    }
}
