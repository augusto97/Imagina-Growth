<?php

declare(strict_types=1);

namespace App\Domain\Billing\Models;

use App\Domain\Billing\Gateways\GatewayCharge;
use App\Domain\Billing\Payments\RejectionText;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Money\Decimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * El cobro automático del plan de una cuenta (0.74.0, modulos.md M21): lo autoriza el dueño en Mercado Pago o PayPal y la
 * pasarela cobra cada mes o cada año.
 *
 * @property string $id
 * @property string $account_id
 * @property string|null $workspace_id
 * @property string $provider mercadopago | paypal
 * @property string|null $external_id
 * @property string|null $external_plan_id
 * @property bool $test
 * @property string $status pending | active | past_due | cancelled | expired
 * @property string $plan_id
 * @property string $cycle monthly | annual
 * @property int $months
 * @property string $currency
 * @property string $amount
 * @property int $businesses
 * @property int $extras
 * @property list<array{concept: string, quantity: int, unit_price: string}> $lines
 * @property string|null $adjustment
 * @property string|null $payer_email
 * @property string|null $approve_url
 * @property Carbon|null $start_at
 * @property Carbon|null $apply_at
 * @property Carbon|null $activated_at
 * @property Carbon|null $applied_at
 * @property Carbon|null $next_charge_at
 * @property Carbon|null $told_charge_at el cobro del que ya se avisó por correo (0.87.0, `UpcomingCharges`)
 * @property Carbon|null $last_charge_at
 * @property Carbon|null $failed_at
 * @property bool $retrying
 * @property Carbon|null $missing_since activa, pero sin el cobro que le tocaba
 * @property string|null $cancel_mode invoices | plan
 * @property string|null $cancel_reason
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $ends_at
 * @property Carbon|null $plan_ended_at
 * @property Carbon|null $provider_ended_at
 * @property string|null $replaces_id
 * @property string|null $created_by
 * @property Carbon|null $last_synced_at
 * @property Carbon|null $created_at
 */
class BillingSubscription extends Model
{
    use HasPrefixedUlid;

    public const ID_PREFIX = 'bsub';

    public const PENDING = 'pending';

    public const ACTIVE = 'active';

    public const PAST_DUE = 'past_due';

    public const CANCELLED = 'cancelled';

    public const EXPIRED = 'expired';

    /** Las que cobran (o van a cobrar) solas. */
    public const LIVE = [self::ACTIVE, self::PAST_DUE];

    /** Al cancelar: sigue con el plan y paga cada factura, o deja el plan al terminar lo pagado. */
    public const TO_INVOICES = 'invoices';

    public const END_PLAN = 'plan';

    protected $fillable = [
        'account_id', 'workspace_id', 'provider', 'external_id', 'external_plan_id', 'test', 'status', 'plan_id', 'cycle', 'months', 'currency', 'amount',
        'businesses', 'extras', 'lines', 'adjustment', 'payer_email', 'approve_url', 'start_at', 'apply_at', 'activated_at', 'applied_at', 'next_charge_at',
        'told_charge_at', 'last_charge_at', 'failed_at', 'retrying', 'missing_since', 'cancel_mode', 'cancel_reason', 'cancelled_at', 'ends_at', 'plan_ended_at', 'provider_ended_at',
        'replaces_id', 'created_by', 'last_synced_at',
    ];

    protected $hidden = ['payer_email', 'approve_url'];

    protected function casts(): array
    {
        return [
            'test' => 'boolean', 'months' => 'integer', 'amount' => 'decimal:2', 'businesses' => 'integer', 'extras' => 'integer', 'lines' => 'array',
            'adjustment' => 'decimal:2', 'payer_email' => 'encrypted', 'start_at' => 'datetime', 'apply_at' => 'datetime', 'activated_at' => 'datetime',
            'applied_at' => 'datetime', 'next_charge_at' => 'datetime', 'told_charge_at' => 'datetime', 'last_charge_at' => 'datetime', 'failed_at' => 'datetime', 'retrying' => 'boolean', 'missing_since' => 'datetime',
            'cancelled_at' => 'datetime', 'ends_at' => 'datetime', 'plan_ended_at' => 'datetime', 'provider_ended_at' => 'datetime', 'last_synced_at' => 'datetime',
        ];
    }

    /** @param Builder<BillingSubscription> $query */
    public function scopeLive(Builder $query): void
    {
        $query->whereIn('status', self::LIVE);
    }

    public static function liveFor(string $accountId): ?self
    {
        return self::query()->live()->where('account_id', $accountId)->latest('activated_at')->latest('id')->first();
    }

    public function live(): bool
    {
        return in_array($this->status, self::LIVE, true);
    }

    /** Lo que cuesta al mes (con pago anual, el equivalente mensual). */
    public function monthly(): string
    {
        return $this->months > 1 ? Decimal::div((string) $this->amount, $this->months) : (string) $this->amount;
    }

    /** Hasta cuándo está pagado: el siguiente cobro o, si todavía no hay ninguno, el primero. */
    public function paidThrough(): ?Carbon
    {
        if ($this->last_charge_at === null) {
            return $this->start_at;
        }

        return $this->next_charge_at;
    }

    /** Cuándo es el siguiente cobro: el que dice la pasarela o, antes del primero, la fecha en que empieza. */
    public function nextCharge(): ?Carbon
    {
        return $this->next_charge_at ?? ($this->last_charge_at === null ? $this->start_at : null);
    }

    /** Por qué no pasó el último cobro, si la pasarela lo dice. */
    public function failedReason(): ?string
    {
        if ($this->status !== self::PAST_DUE) {
            return null;
        }
        $detail = BillingPayment::query()->where('subscription_id', $this->id)->where('kind', BillingPayment::CHARGE)->where('status', GatewayCharge::REJECTED)->latest('id')->value('detail');

        return RejectionText::for(is_string($detail) ? $detail : null);
    }

    /** @return array<string, mixed> */
    public function toPublicArray(): array
    {
        return [
            'id' => $this->publicId(), 'provider' => $this->provider, 'test' => $this->test, 'status' => $this->status,
            'plan_id' => $this->plan_id, 'cycle' => $this->cycle, 'currency' => $this->currency, 'amount' => (string) $this->amount,
            'businesses' => $this->businesses, 'start_at' => $this->start_at?->toIso8601String(), 'apply_at' => $this->apply_at?->toIso8601String(),
            'next_charge_at' => $this->nextCharge()?->toIso8601String(),
            'last_charge_at' => $this->last_charge_at?->toIso8601String(), 'failed_at' => $this->failed_at?->toIso8601String(), 'retrying' => $this->retrying,
            'failed_reason' => $this->failedReason(), 'cancel_mode' => $this->cancel_mode, 'cancel_reason' => $this->cancel_reason, 'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'ends_at' => $this->ends_at?->toIso8601String(), 'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
