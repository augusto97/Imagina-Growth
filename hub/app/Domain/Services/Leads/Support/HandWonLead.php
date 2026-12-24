<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Support;

use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Leads\Models\Lead;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * El lead que alguien ya había ganado a mano por la venta que ahora se paga (0.76.0): el vendedor cierra por el chat,
 * marca «Compró» y el pedido o el enlace de cobro se paga después. Sin enlazarlos, la misma venta sumaba dos veces.
 *
 * Es de la misma persona, se creó antes del pago, se ganó como mucho `DAYS` días antes y no tiene otro pedido enlazado.
 * Lo pagado llega al menos a la mitad de su valor (una compra chica no se come un negocio grande que cerró aparte),
 * salvo un anticipo, que es una parte a propósito. Si ya tiene cobros pagados, solo otro cobro que quepa en lo que falta.
 */
final class HandWonLead
{
    public const DAYS = 30;

    /** @param 'order'|'payment'|'deposit' $kind lo que se pagó: un pedido, un cobro por enlace o su anticipo */
    public static function for(string $contactId, CarbonInterface $paidAt, string $amount, string $kind): ?Lead
    {
        return self::recent($paidAt)->where('contact_id', $contactId)->where('created_at', '<=', $paidAt)->orderByDesc('won_at')->get()
            ->first(fn (Lead $lead): bool => self::fits($lead, (float) $amount, $kind));
    }

    /** ¿Hay alguno en el espacio de trabajo? (para no encolar nada si no lo hay). Un pedido puede llegar unos días después de pagarse. */
    public static function any(): bool
    {
        return self::recent(now()->subDays(7))->exists();
    }

    private static function fits(Lead $lead, float $amount, string $kind): bool
    {
        $value = (float) ($lead->value_ws ?? 0);
        $paid = (float) PaymentLink::query()->where('lead_id', $lead->id)->where('status', 'paid')->where('counts_in', 'lead')->sum('paid_amount');
        if ($paid > 0) {
            return $kind !== 'order' && $paid + $amount <= $value;
        }

        return $kind === 'deposit' || $amount * 2 >= $value;
    }

    /** @return Builder<Lead> */
    private static function recent(CarbonInterface $paidAt): Builder
    {
        // Una venta que ya venía ganada de otro programa (0.92.0) no se lleva un pago nuevo: el pago es otra venta.
        return BroughtLeads::wonHere(Lead::query()->whereNull('won_order_id')->whereNull('lost_at')->where('won_at', '>=', $paidAt->toImmutable()->subDays(self::DAYS)));
    }
}
