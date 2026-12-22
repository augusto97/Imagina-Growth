<?php

declare(strict_types=1);

namespace App\Domain\Payments\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Un enlace de pago o anticipo (0.51.0) que salió desde un chat o un lead, con la pasarela del negocio. Al pagarse gana el
 * lead (`counts_in = lead`) o, si la persona no tiene lead, cuenta solo (`counts_in = charge`) en las ventas desde
 * conversaciones. Sin datos personales: el concepto lo escribe el equipo y del pagador no se guarda nada.
 * El de una cita que se paga antes (0.79.0, `created_via = booking`) lleva `booking_id`: el del apartado, que también es el
 * de la cita.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $payment_account_id
 * @property string $provider
 * @property string|null $contact_id null si la persona se borró (`DeleteContactData`)
 * @property string|null $conversation_id
 * @property string|null $lead_id
 * @property string $kind payment | deposit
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
 * @property string $created_via inbox | lead | booking (0.79.0) | api (0.80.0) | ai (0.80.0, el agente)
 * @property string|null $created_by
 * @property CarbonInterface|null $checked_at
 * @property string|null $booking_id la hora apartada (y la cita) que paga (0.79.0)
 * @property CarbonInterface|null $processing_at cuándo avisó la pasarela que el pago está en proceso, como un PSE (0.79.0)
 * @property string|null $review_reason short (llegó un pago por menos) | duplicate (pagaron dos veces): qué hay que revisar (0.81.0)
 * @property string|null $received_amount lo que ha entrado de un enlace que no se completó (0.81.0)
 * @property CarbonInterface|null $reminded_at el último «Recordar» (0.81.0)
 * @property CarbonInterface|null $created_at
 */
class PaymentLink extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'pyl';

    public const KINDS = ['payment', 'deposit'];

    public const STATUSES = ['pending', 'paid', 'expired', 'cancelled', 'refunded'];

    protected $fillable = [
        'workspace_id', 'payment_account_id', 'provider', 'contact_id', 'conversation_id', 'lead_id', 'kind', 'concept', 'amount', 'currency', 'url',
        'external_id', 'status', 'expires_at', 'paid_at', 'paid_amount', 'provider_payment_id', 'payment_method', 'counts_in', 'message_id',
        'created_via', 'created_by', 'checked_at', 'booking_id', 'processing_at', 'review_reason', 'received_amount', 'reminded_at',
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
            'reminded_at' => 'datetime',
        ];
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }
}
