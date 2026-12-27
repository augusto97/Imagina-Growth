<?php

declare(strict_types=1);

namespace App\Domain\Payments\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Money\Decimal;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Un enlace de pago o anticipo (0.51.0) que salió desde un chat o un lead, con la pasarela del negocio. Al pagarse gana el
 * lead (`counts_in = lead`) o, si la persona no tiene lead, cuenta solo (`counts_in = charge`) en las ventas desde
 * conversaciones. Sin datos personales: el concepto lo escribe el equipo y del pagador no se guarda nada.
 * El de una cita que se paga antes (0.79.0, `created_via = booking`) lleva `booking_id`: el del apartado, que también es el
 * de la cita. El del saldo (0.82.0, docs/diseno/anticipos-citas.md §5.3) no lleva `booking_id`, que es el pago que confirma la
 * cita, sino `balance_for`; lo que se pagó en el negocio es la misma fila, ya pagada, con `provider = manual` y sin URL ni cuenta.
 * El de un paquete de sesiones (0.83.0, docs/diseno/paquetes-sesiones.md §3) lleva `package_purchase_id`: es la venta completa.
 * El de una cotización (0.92.0, docs/diseno/venta-en-el-chat.md §2.3) lleva `sales_quote_id`, sea el anticipo, todo o lo que faltaba.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $payment_account_id null solo en lo pagado en el negocio (0.82.0)
 * @property string $provider mercadopago | wompi | manual (0.82.0)
 * @property string|null $contact_id null si la persona se borró (`DeleteContactData`)
 * @property string|null $conversation_id
 * @property string|null $lead_id
 * @property string $kind payment | deposit | balance (0.82.0, el saldo de una cita)
 * @property string $concept
 * @property string $amount
 * @property string $currency
 * @property string|null $url
 * @property string|null $external_id
 * @property string $status pending | paid | expired | cancelled | refunded (0.69.9: pagado y después devuelto, anulado o con contracargo)
 * @property CarbonInterface|null $expires_at
 * @property CarbonInterface|null $paid_at
 * @property string|null $paid_amount
 * @property string|null $provider_payment_id
 * @property string|null $payment_method
 * @property string|null $counts_in lead | charge
 * @property string|null $message_id
 * @property string $created_via inbox | lead | booking (0.79.0) | api (0.80.0) | ai (0.80.0, el agente) | quote (0.92.0, la página de su cotización, o lo que se anotó en ella)
 * @property string|null $created_by
 * @property CarbonInterface|null $checked_at
 * @property string|null $booking_id la hora apartada (y la cita) que paga (0.79.0)
 * @property CarbonInterface|null $processing_at cuándo avisó la pasarela que el pago está en proceso, como un PSE (0.79.0)
 * @property string|null $review_reason short (llegó un pago por menos) | duplicate (pagaron dos veces): qué hay que revisar (0.81.0)
 * @property string|null $received_amount lo que ha entrado de un enlace que no se completó (0.81.0) o, en un saldo pagado de más, todo lo que entró (0.82.0)
 * @property string|null $refunded_amount lo que se devolvió a medias de un cobro que sigue pagado (0.84.0): `paid_amount` es lo que queda
 * @property CarbonInterface|null $reminded_at el último «Recordar» (0.81.0)
 * @property string|null $balance_for la cita cuyo saldo paga (0.82.0)
 * @property string|null $package_purchase_id la compra del paquete de sesiones que paga (0.83.0)
 * @property string|null $sales_quote_id la cotización que paga (0.92.0): cuánto le han pagado lo dice `QuoteMoney`
 * @property int|null $sales_quote_version qué versión de la cotización paga
 * @property string|null $client_id el que mandó el panel al cobrar (0.84.0): repetirlo es el mismo cobro
 * @property string|null $note la nota de quien registró un pago en el negocio (0.82.0), cifrada
 * @property CarbonInterface|null $created_at
 */
class PaymentLink extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'pyl';

    /** Los que elige una persona al cobrar; el del saldo lo pone la agenda. */
    public const KINDS = ['payment', 'deposit'];

    /** Lo que falta de una cita que se reservó con un anticipo (0.82.0). */
    public const BALANCE = 'balance';

    /** Lo que se pagó en el negocio, sin pasarela (0.82.0). */
    public const MANUAL = 'manual';

    /** Lo pagó por transferencia y lo avisó el banco (0.96.0, `ConfirmBankPayment`): el enlace era de una pasarela y ya no se puede pagar ahí. */
    public const BANK = 'bank';

    public const STATUSES = ['pending', 'paid', 'expired', 'cancelled', 'refunded'];

    protected $fillable = [
        'workspace_id', 'payment_account_id', 'provider', 'contact_id', 'conversation_id', 'lead_id', 'kind', 'concept', 'amount', 'currency', 'url',
        'external_id', 'status', 'expires_at', 'paid_at', 'paid_amount', 'provider_payment_id', 'payment_method', 'counts_in', 'message_id',
        'created_via', 'created_by', 'checked_at', 'booking_id', 'processing_at', 'review_reason', 'received_amount', 'reminded_at',
        'balance_for', 'note', 'package_purchase_id', 'sales_quote_id', 'sales_quote_version', 'client_id', 'refunded_amount',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
            'checked_at' => 'datetime',
            'processing_at' => 'datetime',
            'received_amount' => 'decimal:2',
            'refunded_amount' => 'decimal:2',
            'reminded_at' => 'datetime',
            'note' => 'encrypted',
        ];
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    /**
     * Venció sin que lo pagaran y `igr:payments:check` todavía no lo cierra (0.84.0): ya no es algo que falte por cobrar. Con un pago
     * en proceso sigue pendiente.
     */
    public function overdue(): bool
    {
        return $this->isPending() && $this->processing_at === null && $this->expires_at?->isPast() === true;
    }

    /**
     * Los que de verdad faltan por pagar: lo contrario de `overdue`, en la consulta.
     *
     * @param  Builder<PaymentLink>  $query
     * @return Builder<PaymentLink>
     */
    public static function live(Builder $query): Builder
    {
        return $query->where('status', 'pending')->where(fn (Builder $w) => $w->whereNotNull('processing_at')->orWhereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /** Lo que contó al pagarse: lo que queda y lo que se le devolvió después a medias (0.84.0). */
    public function counted(): string
    {
        return Decimal::add(Decimal::of($this->paid_amount ?? '0'), Decimal::of($this->refunded_amount ?? '0'));
    }

    /** El de una cita (la reserva o su saldo), un paquete (0.83.0) o una cotización (0.92.0): se anota si su pago está en proceso (un PSE), para no cobrarlo otra vez. */
    public function forAppointment(): bool
    {
        return $this->booking_id !== null || $this->balance_for !== null || $this->package_purchase_id !== null || $this->sales_quote_id !== null;
    }

    /** El pago no pasó por la pasarela: lo anotó el equipo o lo avisó el banco (0.96.0). No hay un número que buscar ahí para devolverlo. */
    public function outside(): bool
    {
        return in_array($this->provider, [self::MANUAL, self::BANK], true);
    }

    /** El número del pago en la pasarela. */
    public function gatewayPayment(): ?string
    {
        return $this->outside() ? null : $this->provider_payment_id;
    }

    /**
     * Un paquete que el equipo registró con una fecha de antes (0.83.0): la venta cuenta en su día, pero no gana el lead que esa
     * persona tiene abierto hoy ni dispara automatizaciones o avisos como si acabara de pagar.
     */
    public function registeredLate(): bool
    {
        return $this->package_purchase_id !== null && $this->provider === self::MANUAL && $this->paid_at !== null && $this->paid_at->lt(now()->subHours(48));
    }
}
