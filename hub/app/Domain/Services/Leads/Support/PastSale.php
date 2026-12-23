<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Support;

use App\Domain\Commerce\Models\Order;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Leads\Jobs\WinLeadFromOrder;
use App\Domain\Services\Leads\Models\Lead;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * La venta de un lead que salió de ganado (0.84.0, modulos.md M18). `leads.last_win` la recuerda mientras está fuera: cuándo se
 * ganó (`at`), cuándo salió (`left`), cuánto valía (`value`) y el pedido que la pagó (`order`). Al volver a ganarse dice si es la misma
 * venta, que no se cuenta dos veces ni se repite en los anuncios, u otra, que lleva la fecha de hoy:
 *
 * - **La ganó un pedido:** es la misma si ese pedido sigue siendo una venta, salvo que la persona diga que es otra o que valga más del
 *   doble que él (como en `HandWonLead`).
 * - **La ganó el equipo o un cobro:** es la misma si salió hace `SAME_SALE_DAYS` días o menos, o si ya había pagado algo por sus enlaces.
 * - **La gana un pago nuevo:** siempre es otra (`startOver`).
 *
 * Fuera de ganado, lo pagado por los enlaces del lead cuenta en su fecha (`MoneyGenerated::linkCharges`).
 */
final class PastSale
{
    public const SAME_SALE_DAYS = 7;

    /** El lead deja de estar ganado. */
    public static function remember(Lead $lead, CarbonInterface $wonAt): void
    {
        $lead->last_win = array_filter(['at' => $wonAt->toIso8601String(), 'left' => now()->toIso8601String(), 'value' => $lead->value_ws, 'order' => $lead->won_order_id], fn ($v) => $v !== null);
    }

    /**
     * La venta a la que vuelve un lead que se gana otra vez, o null si es otra. `$sameOrder`: lo que dijo la persona sobre ese pedido
     * (null: se deduce).
     *
     * @return array{at: CarbonInterface, order: Order|null}|null
     */
    public static function back(Lead $lead, ?string $value, ?bool $sameOrder): ?array
    {
        $last = $lead->last_win;
        if ($last === null) {
            return null;
        }
        $at = CarbonImmutable::parse((string) $last['at']);
        if (! isset($last['order'])) {
            return self::recent($last) || self::paidByLinks($lead) !== null ? ['at' => $at, 'order' => null] : null;
        }
        $order = $sameOrder === false ? null : Order::query()->find($last['order']);
        $fits = $sameOrder === true || $value === null || (float) $value <= 2 * (float) ($order->total_ws ?? 0);

        return $order !== null && WinLeadFromOrder::isSale($order) && $fits ? ['at' => $at, 'order' => $order] : null;
    }

    /**
     * Un pago nuevo gana un lead que había salido de ganado: es otra venta, con la fecha de hoy. La anterior queda aparte: lo que ya había
     * pagado sigue contando en su fecha y el valor del lead empieza de nuevo (salvo que el equipo le haya puesto otro).
     */
    public static function startOver(Lead $lead): void
    {
        $last = $lead->last_win;
        if ($last === null || $lead->won_at !== null) {
            return;
        }
        if ((self::setApart($lead) > 0 || isset($last['order'])) && $lead->value_ws === ($last['value'] ?? null)) {
            $lead->value_ws = null;
        }
        $lead->last_win = null;
        $lead->save();
    }

    /** Lo que había pagado por sus enlaces cuenta solo, en su fecha: ya no es parte del valor del lead. @return int cuántos cobros */
    public static function setApart(Lead $lead): int
    {
        return PaymentLink::query()->where('lead_id', $lead->id)->where('status', 'paid')->where('counts_in', 'lead')->update(['counts_in' => 'charge']);
    }

    /** ¿El valor que tiene es el del pedido con el que ya se había ganado? */
    public static function valueIsOfItsOrder(Lead $lead): bool
    {
        return isset($lead->last_win['order']) && $lead->value_ws !== null && $lead->value_ws === ($lead->last_win['value'] ?? null);
    }

    /** Lo pagado por los enlaces que cuentan en este lead, o null si no ha pagado nada. */
    public static function paidByLinks(Lead $lead): ?string
    {
        $paid = Decimal::of((string) PaymentLink::query()->where('lead_id', $lead->id)->where('status', 'paid')->where('counts_in', 'lead')->sum('paid_amount'));

        return (float) $paid > 0 ? $paid : null;
    }

    /** @param array<string, string> $last */
    private static function recent(array $last): bool
    {
        return CarbonImmutable::parse((string) $last['left'])->gte(now()->subDays(self::SAME_SALE_DAYS));
    }
}
