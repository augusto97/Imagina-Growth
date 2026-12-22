<?php

declare(strict_types=1);

namespace App\Domain\Referrals\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Pedido atribuido a un afiliado con su comisión: `pending` (pagado, esperando que
 * se complete y pase el periodo de devolución) → `approved` → `paid` (pago manual
 * exportado), o `void` si se cancela o reembolsa antes de pagarse. Con `held_at`, una
 * `pending` de un pedido viejo que espera que el negocio la apruebe (0.78.0).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $affiliate_id
 * @property string $order_id
 * @property string $via coupon | link
 * @property string $amount_ws
 * @property string $commission_ws
 * @property string $status
 * @property CarbonInterface|null $qualifies_at
 * @property CarbonInterface|null $held_at
 * @property CarbonInterface|null $approved_at
 * @property CarbonInterface|null $paid_at
 * @property string|null $void_reason
 * @property CarbonInterface|null $created_at
 */
class AffiliateConversion extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'afc';

    public const STATUSES = ['pending', 'approved', 'paid', 'void'];

    protected $fillable = ['workspace_id', 'affiliate_id', 'order_id', 'via', 'amount_ws', 'commission_ws', 'status', 'qualifies_at', 'held_at', 'approved_at', 'paid_at', 'void_reason'];

    protected function casts(): array
    {
        return [
            'qualifies_at' => 'datetime',
            'held_at' => 'datetime',
            'approved_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    /**
     * Las que esperan que el negocio las apruebe porque ya habían cumplido el plazo al actualizar (0.78.0).
     *
     * @return Builder<AffiliateConversion>
     */
    public static function held(): Builder
    {
        return self::query()->where('status', 'pending')->whereNotNull('held_at');
    }
}
