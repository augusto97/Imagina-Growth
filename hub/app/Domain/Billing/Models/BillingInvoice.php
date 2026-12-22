<?php

declare(strict_types=1);

namespace App\Domain\Billing\Models;

use App\Domain\Billing\Payments\InvoiceLink;
use App\Support\Ids\HasPrefixedUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Factura de una cuenta (M21, v1 manual o con enlace de pago). Es de la cuenta, no
 * de un espacio de trabajo: las consultas siempre filtran por `account_id`.
 *
 * @property string $id
 * @property string $account_id
 * @property string $number
 * @property string $source manual | subscription | adjustment (0.74.0)
 * @property string|null $subscription_id
 * @property string|null $charge_id el cobro de la pasarela que la generó
 * @property Carbon $period
 * @property int $months cuántos meses del plan paga (12: el año completo, 0.72.0)
 * @property int|null $businesses cuántos negocios cubre
 * @property list<array{concept: string, quantity: int|float, unit_price: string, total: string}> $lines
 * @property string $total
 * @property string $currency
 * @property string $status draft | sent | paid | void | overdue | refunded
 * @property string|null $payment_url
 * @property string|null $pdf_path
 * @property Carbon|null $sent_at
 * @property Carbon|null $due_at
 * @property Carbon|null $paid_at
 * @property string|null $paid_method con qué pagaron una marcada a mano (0.81.0, `InvoiceLifecycle::METHODS`)
 * @property string|null $settled_by quién la marcó a mano como pagada o anulada
 * @property Carbon|null $settled_at
 * @property string|null $issued_by
 * @property string|null $notes
 */
class BillingInvoice extends Model
{
    use HasPrefixedUlid;

    public const ID_PREFIX = 'inv';

    public const MANUAL = 'manual';

    public const SUBSCRIPTION = 'subscription';

    /** La diferencia de lo que queda del periodo al subir de plan con una suscripción. */
    public const ADJUSTMENT = 'adjustment';

    /** Las que se pueden pagar. */
    public const OPEN = ['sent', 'overdue'];

    /** Las que no cobran nada: no cuentan como mes facturado ni como año pagado. */
    public const CLOSED_UNPAID = ['void', 'refunded'];

    protected $fillable = ['account_id', 'number', 'source', 'subscription_id', 'charge_id', 'period', 'months', 'businesses', 'lines', 'total', 'currency', 'status', 'payment_url', 'pdf_path', 'sent_at', 'due_at', 'paid_at', 'issued_by', 'notes'];

    protected $hidden = ['pdf_path'];

    protected function casts(): array
    {
        return ['period' => 'date', 'months' => 'integer', 'businesses' => 'integer', 'lines' => 'array', 'total' => 'decimal:2', 'sent_at' => 'datetime', 'due_at' => 'datetime', 'paid_at' => 'datetime', 'settled_at' => 'datetime'];
    }

    /** El último mes que paga (Y-m): el suyo o, en una anual, el que cierra los doce. */
    public function paidUntil(): string
    {
        return $this->period->copy()->startOfMonth()->addMonthsNoOverflow(max(1, (int) $this->months) - 1)->format('Y-m');
    }

    /** «enero 2027» o, en una anual, «enero 2027 a diciembre 2027». */
    public function periodText(): string
    {
        $text = fn (Carbon $date): string => $date->copy()->settings(['locale' => 'es'])->isoFormat('MMMM YYYY');
        $from = $text($this->period);

        return $this->months > 1 ? __(':from a :to', ['from' => $from, 'to' => $text(Carbon::parse($this->paidUntil().'-01'))]) : $from;
    }

    /** @return array<string, mixed> */
    public function toPublicArray(): array
    {
        return [
            'id' => $this->publicId(), 'number' => $this->number, 'period' => $this->period->format('Y-m'), 'months' => (int) ($this->months ?: 1), 'period_end' => $this->paidUntil(),
            'lines' => $this->lines, 'total' => (string) $this->total, 'currency' => $this->currency, 'status' => $this->status,
            // El botón «Pagar»: la página con Mercado Pago y PayPal o el enlace propio; ninguno mientras la pasarela reintenta el cobro.
            'payment_url' => InvoiceLink::retrying($this) ? null : app(InvoiceLink::class)->for($this), 'source' => $this->source ?: self::MANUAL,
            'due_at' => $this->due_at?->toIso8601String(), 'paid_at' => $this->paid_at?->toIso8601String(),
            'sent_at' => $this->sent_at?->toIso8601String(), 'has_pdf' => $this->pdf_path !== null, 'notes' => $this->notes,
        ];
    }
}
