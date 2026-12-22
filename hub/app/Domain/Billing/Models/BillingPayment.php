<?php

declare(strict_types=1);

namespace App\Domain\Billing\Models;

use App\Domain\Billing\Gateways\GatewayCharge;
use App\Support\Ids\HasPrefixedUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Un pago a la plataforma, o el intento (0.74.0, modulos.md M21).
 *
 * - `checkout`: la persona abrió la pasarela para pagar una factura (`external_id`: la preferencia de Mercado Pago o la
 *   orden de PayPal). En PayPal la misma fila pasa a pagada; en Mercado Pago el pago llega como `payment`.
 * - `payment`: un pago suelto de Mercado Pago, por su id.
 * - `charge`: un cobro de una suscripción.
 *
 * `review` marca lo que tiene que ver una persona: un pago repetido, uno que no cuadra con ninguna factura o una devolución.
 *
 * @property string $id
 * @property string $account_id
 * @property string|null $invoice_id
 * @property string|null $subscription_id
 * @property string $provider
 * @property string $kind
 * @property string $external_id
 * @property string|null $payment_id
 * @property string $status started | pending | approved | rejected | reversed | abandoned
 * @property string $amount
 * @property string $refunded_amount
 * @property string $currency
 * @property string|null $method
 * @property string|null $detail por qué se rechazó (el código de la pasarela)
 * @property string|null $review duplicate | unapplied | after_cancel | mismatch | reversed | partial
 * @property Carbon|null $reviewed_at
 * @property bool $test
 * @property Carbon|null $paid_at
 * @property Carbon|null $created_at
 */
class BillingPayment extends Model
{
    use HasPrefixedUlid;

    public const ID_PREFIX = 'bpay';

    public const CHECKOUT = 'checkout';

    public const PAYMENT = 'payment';

    public const CHARGE = 'charge';

    protected $fillable = ['account_id', 'invoice_id', 'subscription_id', 'provider', 'kind', 'external_id', 'payment_id', 'status', 'amount', 'refunded_amount', 'currency', 'method', 'detail', 'review', 'reviewed_at', 'test', 'paid_at'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'refunded_amount' => 'decimal:2', 'test' => 'boolean', 'paid_at' => 'datetime', 'reviewed_at' => 'datetime'];
    }

    /**
     * ¿Se queda como está aunque la pasarela diga ahora `$status`? El dinero que entró solo lo saca una devolución o un
     * contracargo: una disputa abierta, un aviso viejo o un rechazo que llega tarde no lo cambian. Lo devuelto ya no cambia.
     */
    public function keeps(string $status): bool
    {
        return $this->status === $status || $this->status === GatewayCharge::REVERSED
            || ($this->status === GatewayCharge::APPROVED && $status !== GatewayCharge::REVERSED);
    }

    /** @return array<string, mixed> */
    public function toPublicArray(): array
    {
        return [
            'id' => $this->publicId(), 'provider' => $this->provider, 'kind' => $this->kind, 'status' => $this->status, 'amount' => (string) $this->amount,
            'refunded' => (float) $this->refunded_amount > 0 ? (string) $this->refunded_amount : null, 'currency' => $this->currency, 'method' => $this->method, 'review' => $this->review, 'test' => $this->test,
            'reference' => $this->payment_id ?? $this->external_id,
            'paid_at' => $this->paid_at?->toIso8601String(), 'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
