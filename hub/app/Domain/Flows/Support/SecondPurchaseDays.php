<?php

declare(strict_types=1);

namespace App\Domain\Flows\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Lo normal en la tienda entre la primera y la segunda compra: la mediana de días de las segundas compras pagadas
 * (hasta 2.000), o 45 días si hay menos de 20 (`measured` = false). Es **la** regla del disparador por fecha
 * `second_purchase_due` (flujo 9, «Segunda compra»): la usa `DateTriggersCommand` para saber a quién le toca y el
 * constructor para decirlo en palabras («cuando lleva N días sin volver, lo normal en tu tienda»; revisión M4).
 */
final class SecondPurchaseDays
{
    public const FALLBACK = 45;

    public const MIN_SAMPLE = 20;

    /** @return array{days: int, measured: bool} */
    public static function for(string $workspaceId): array
    {
        $days = DB::table('orders as o2')
            ->join('orders as o1', fn ($j) => $j->on('o1.contact_id', '=', 'o2.contact_id')->where('o1.workspace_id', $workspaceId)->where('o1.order_index', 1))
            ->where('o2.workspace_id', $workspaceId)->where('o2.order_index', 2)->where('o2.is_paid', true)
            ->selectRaw('DATEDIFF(o2.created_at, o1.created_at) AS d')->limit(2000)->pluck('d')
            ->map(fn ($d) => (int) $d)->sort()->values();
        if ($days->count() < self::MIN_SAMPLE) {
            return ['days' => self::FALLBACK, 'measured' => false];
        }

        return ['days' => max(7, (int) $days[intdiv($days->count(), 2)]), 'measured' => true];
    }

    /**
     * Lo mismo, guardado una hora por espacio de trabajo (para las pantallas: cambia despacio).
     *
     * @return array{days: int, measured: bool}
     */
    public static function cached(string $workspaceId): array
    {
        /** @var array{days: int, measured: bool} */
        return Cache::remember('ws:'.$workspaceId.':flows:second_purchase_days', 3600, fn () => self::for($workspaceId));
    }
}
